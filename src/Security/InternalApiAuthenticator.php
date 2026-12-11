<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Security;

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
    ) {
    }

    public function supports(Request $request): bool
    {
        // Closed-by-default: if neither token is configured, the firewall never authenticates,
        // so access_control denies the request rather than letting an empty token match.
        if ($this->internalApiToken === '' && $this->aiToken === '') {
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

            if ($this->isFromAiNetwork($request) === false) {
                throw new CustomUserMessageAuthenticationException('This token is not accepted from this address.');
            }

            return self::passport(self::AI_USER_IDENTIFIER);
        }

        throw new CustomUserMessageAuthenticationException('Invalid internal API token.');
    }

    /**
     * The raw TCP peer, never getClientIp(): production trusts private subnets as proxies, so getClientIp() would take
     * the client's word from X-Forwarded-For.
     */
    private function isFromAiNetwork(Request $request): bool
    {
        $networks = array_values(array_filter(array_map(trim(...), explode(',', $this->aiNetworkCidr)), static fn (string $network): bool => $network !== ''));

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
