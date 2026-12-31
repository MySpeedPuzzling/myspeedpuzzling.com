<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\RegisterLiveCardToken;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\LiveCardTokenCall;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\PushInstallationCookie;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * An iPhone's lock screen card tells its token through the page, under the player's session
 * (docs/features/mobile-apps/lock-screen.md "Tokens"). With the token that starts cards it gets a secret for the calls it makes
 * itself while no page is open (TakeLiveCardTokenController); it is said once, only its hash is kept.
 *
 * The installation's cookie is set here too, like by the push registration: it says later which phone a stopwatch was tapped on.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class RegisterLiveCardTokenController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'live_card_token';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CsrfTokenManagerInterface $csrfTokenManager,
        readonly private RateLimiterFactoryInterface $liveCardTokenLimiter,
        readonly private MessageBusInterface $messageBus,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/native/live-card/register',
        name: 'native_live_card_register',
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['POST'],
    )]
    public function __invoke(Request $request): Response
    {
        // Android has no card tokens
        if (PlatformDetector::fromRequest($request) !== Platform::Ios) {
            throw new NotFoundHttpException();
        }

        if ($this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, (string) $request->headers->get('X-CSRF-Token', ''))) === false) {
            return new JsonResponse(['error' => 'invalid_csrf_token'], Response::HTTP_FORBIDDEN);
        }

        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return new JsonResponse(['error' => 'no_profile'], Response::HTTP_FORBIDDEN);
        }

        if ($this->liveCardTokenLimiter->create($player->playerId)->consume()->isAccepted() === false) {
            return new JsonResponse(['error' => 'rate_limited'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $call = LiveCardTokenCall::fromJson($request->getContent());

        if ($call === null) {
            return new JsonResponse(['error' => 'invalid_token'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $secret = $call->cardId === null ? bin2hex(random_bytes(32)) : null;

        $this->messageBus->dispatch(new RegisterLiveCardToken(
            playerId: $player->playerId,
            installationId: $call->installationId,
            environment: $call->environment,
            cardId: $call->cardId,
            token: $call->token,
            secretHash: $secret !== null ? hash('sha256', $secret) : null,
        ));

        $response = new JsonResponse(['registered' => true, ...($secret !== null ? ['secret' => $secret] : [])]);
        $response->headers->setCookie(PushInstallationCookie::create($request, $call->installationId, $this->clock->now()));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
