<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Security;

use SpeedPuzzling\Web\Controller\InternalApi\ClaimPuzzleImagesController;
use SpeedPuzzling\Web\Controller\InternalApi\GetPuzzleDifficultyEstimateModelController;
use SpeedPuzzling\Web\Controller\InternalApi\ListPuzzleDifficultyLabelsController;
use SpeedPuzzling\Web\Controller\InternalApi\ListPuzzleImageAnalysesController;
use SpeedPuzzling\Web\Controller\InternalApi\ListPuzzleImagesController;
use SpeedPuzzling\Web\Controller\InternalApi\ListPuzzlesMissingDifficultyEstimateController;
use SpeedPuzzling\Web\Controller\InternalApi\RecordPuzzleDifficultyEstimatesController;
use SpeedPuzzling\Web\Controller\InternalApi\RecordPuzzleImageAnalysesController;
use SpeedPuzzling\Web\Controller\InternalApi\ReleasePuzzleImageClaimsController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

final class InternalApiAuthenticator extends AbstractAuthenticator
{
    private const string HEADER_PREFIX = 'Bearer ';

    public const string USER_IDENTIFIER = 'internal-api';

    public const string ROLE = 'ROLE_INTERNAL_API';

    private const string PATH_PREFIX = '/internal-api/';

    /** The only paths the AI token (INTERNAL_API_AI_TOKEN) opens - docs/features/internal-api.md "AI exports" */
    public const string AI_PATH_PREFIX = '/internal-api/ai/';

    public const string AI_USER_IDENTIFIER = 'internal-api-ai';

    public const string VISION_USER_IDENTIFIER = 'internal-api-vision';

    /**
     * What the image pipeline's token (INTERNAL_API_VISION_TOKEN, the lily `msp-vision` jobs - docs/features/insights/
     * image-pipeline.md "lily") may call, by the routed controller and method: the work list, claims, storing analyses
     * in batches (only VISION_ANALYZERS), the bulk analysis read, the labels, the model record (read), the puzzles missing an
     * estimate and storing estimates - those only where none of the current picture exists (the controller forces
     * `onlyIfMissing`). Nothing else: no change requests, no model record writes, no other admin endpoint.
     *
     * @var array<class-string, list<string>>
     */
    public const array VISION_ROUTES = [
        ListPuzzleImagesController::class => ['GET'],
        ClaimPuzzleImagesController::class => ['POST'],
        ReleasePuzzleImageClaimsController::class => ['POST'],
        RecordPuzzleImageAnalysesController::class => ['POST'],
        ListPuzzleImageAnalysesController::class => ['GET'],
        ListPuzzleDifficultyLabelsController::class => ['GET'],
        GetPuzzleDifficultyEstimateModelController::class => ['GET'],
        ListPuzzlesMissingDifficultyEstimateController::class => ['GET'],
        RecordPuzzleDifficultyEstimatesController::class => ['PUT'],
    ];

    /** The analyzers the image pipeline's token may store results of (lily embeds the whole picture only) */
    public const array VISION_ANALYZERS = ['embed_siglip2_full'];

    /**
     * Whether the request is one the `internal_api` firewall guards. Decoded like the firewall's and the router's own
     * matching (rawurldecode), so `/internal%2Dapi/…` - authenticated and routed like `/internal-api/…` - is one too.
     */
    public static function isInternalApiRequest(Request $request): bool
    {
        return str_starts_with(rawurldecode($request->getPathInfo()), self::PATH_PREFIX);
    }

    public static function isAiRequest(Request $request): bool
    {
        return str_starts_with(rawurldecode($request->getPathInfo()), self::AI_PATH_PREFIX);
    }

    public function __construct(
        #[Autowire(env: 'INTERNAL_API_TOKEN')]
        private readonly string $internalApiToken,
        // Scoped to /internal-api/ai/* - the ai repository's own token, rotatable alone (D8)
        #[Autowire(env: 'INTERNAL_API_AI_TOKEN')]
        private readonly string $aiToken = '',
        // Comma-separated CIDRs the AI token is accepted from, matched against the TCP peer - empty = anywhere
        #[Autowire(env: 'INTERNAL_API_AI_NETWORK_CIDR')]
        private readonly string $aiNetworkCidr = '',
        // Scoped to VISION_ROUTES - the lily image pipeline's own token, rotatable alone
        #[Autowire(env: 'INTERNAL_API_VISION_TOKEN')]
        private readonly string $visionToken = '',
        // Comma-separated CIDRs the vision token is accepted from, matched against the TCP peer - empty = anywhere
        #[Autowire(env: 'INTERNAL_API_VISION_NETWORK_CIDR')]
        private readonly string $visionNetworkCidr = '',
    ) {
    }

    public function supports(Request $request): bool
    {
        // Closed-by-default: if neither token is configured, the firewall never authenticates,
        // so access_control denies the request rather than letting an empty token match.
        if ($this->internalApiToken === '' && $this->aiToken === '' && $this->visionToken === '') {
            return false;
        }

        return str_starts_with($request->headers->get('Authorization', ''), self::HEADER_PREFIX);
    }

    public function authenticate(Request $request): Passport
    {
        $submittedToken = substr($request->headers->get('Authorization', ''), strlen(self::HEADER_PREFIX));

        // Each comparison only when its token is configured: an empty token never matches an empty header
        if ($this->internalApiToken !== '' && hash_equals($this->internalApiToken, $submittedToken)) {
            return self::passport(self::USER_IDENTIFIER);
        }

        if ($this->aiToken !== '' && hash_equals($this->aiToken, $submittedToken)) {
            if (self::isAiRequest($request) === false) {
                throw new CustomUserMessageAuthenticationException('This token is valid for /internal-api/ai/* only.');
            }

            if (self::isFromNetwork($request, $this->aiNetworkCidr) === false) {
                throw new CustomUserMessageAuthenticationException('This token is not accepted from this address.');
            }

            return self::passport(self::AI_USER_IDENTIFIER);
        }

        if ($this->visionToken !== '' && hash_equals($this->visionToken, $submittedToken)) {
            if (self::isVisionRoute($request) === false) {
                throw new CustomUserMessageAuthenticationException('This token is not valid for this endpoint.');
            }

            if (self::isFromNetwork($request, $this->visionNetworkCidr) === false) {
                throw new CustomUserMessageAuthenticationException('This token is not accepted from this address.');
            }

            return self::passport(self::VISION_USER_IDENTIFIER);
        }

        throw new CustomUserMessageAuthenticationException('Invalid internal API token.');
    }

    /**
     * Whether the routed controller and the method are in VISION_ROUTES. The firewall runs after the router, so the
     * route is known here (an unknown path is a 404 before any token is looked at; a request without a controller is
     * refused all the same).
     */
    public static function isVisionRoute(Request $request): bool
    {
        $controller = $request->attributes->get('_controller');

        if (!is_string($controller)) {
            return false;
        }

        $class = str_ends_with($controller, '::__invoke') ? substr($controller, 0, -strlen('::__invoke')) : $controller;

        return in_array($request->getMethod(), self::VISION_ROUTES[$class] ?? [], true);
    }

    /**
     * The raw TCP peer, never getClientIp(): production trusts private subnets as proxies, so getClientIp() would take
     * the client's word from X-Forwarded-For.
     */
    private static function isFromNetwork(Request $request, string $cidrs): bool
    {
        $networks = array_values(array_filter(array_map(trim(...), explode(',', $cidrs)), static fn (string $network): bool => $network !== ''));

        if ($networks === []) {
            return true;
        }

        $peer = $request->server->get('REMOTE_ADDR');

        return is_string($peer) && $peer !== '' && IpUtils::checkIp($peer, $networks);
    }

    private static function passport(string $userIdentifier): SelfValidatingPassport
    {
        return new SelfValidatingPassport(
            new UserBadge(
                $userIdentifier,
                static fn (): InMemoryUser => new InMemoryUser($userIdentifier, null, [self::ROLE]),
            ),
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): null|Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return new JsonResponse(
            ['error' => $exception->getMessageKey()],
            Response::HTTP_UNAUTHORIZED,
        );
    }
}
