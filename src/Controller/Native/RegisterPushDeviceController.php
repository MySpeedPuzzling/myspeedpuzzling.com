<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\RegisterPushDevice;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\PushInstallationCookie;
use SpeedPuzzling\Web\Value\PushPlatform;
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
 * The `push` bridge component's reply, posted by the page (assets/controllers/native_push_controller.js): this phone may
 * push to the signed-in player (docs/features/mobile-apps/push-notifications.md "Devices"). Apps only; the platform must
 * be the user agent's. The installation id goes into an HttpOnly cookie - sign-out reads it.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class RegisterPushDeviceController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'push_device';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CsrfTokenManagerInterface $csrfTokenManager,
        readonly private RateLimiterFactoryInterface $pushRegisterLimiter,
        readonly private MessageBusInterface $messageBus,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/native/push/register',
        name: 'native_push_register',
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $platform = PlatformDetector::fromRequest($request);

        if ($platform->isNativeApp() === false) {
            throw new NotFoundHttpException();
        }

        if ($this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, (string) $request->headers->get('X-CSRF-Token', ''))) === false) {
            return new JsonResponse(['error' => 'invalid_csrf_token'], Response::HTTP_FORBIDDEN);
        }

        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return new JsonResponse(['error' => 'no_profile'], Response::HTTP_FORBIDDEN);
        }

        if ($this->pushRegisterLimiter->create($player->playerId)->consume()->isAccepted() === false) {
            return new JsonResponse(['error' => 'rate_limited'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $pushPlatform = $platform === Platform::Ios ? PushPlatform::Ios : PushPlatform::Android;
        $data = json_decode($request->getContent(), true);

        $installationId = is_array($data) ? ($data['installationId'] ?? null) : null;
        $token = is_array($data) ? ($data['token'] ?? null) : null;
        $environment = PushEnvironment::tryFrom(is_array($data) && is_string($data['environment'] ?? null) ? $data['environment'] : '');
        $appVersion = is_array($data) ? ($data['appVersion'] ?? null) : null;

        if (
            !is_string($installationId) || preg_match(PushInstallationCookie::PATTERN, $installationId) !== 1
            || !is_string($token) || self::isToken($pushPlatform, $token) === false
            || $environment === null
            || ($pushPlatform === PushPlatform::Android && $environment !== PushEnvironment::Production)
            || !is_string($appVersion) || preg_match('/^[0-9A-Za-z.+-]{1,32}$/', $appVersion) !== 1
        ) {
            return new JsonResponse(['error' => 'invalid_device'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->messageBus->dispatch(new RegisterPushDevice(
            playerId: $player->playerId,
            installationId: $installationId,
            platform: $pushPlatform,
            token: $token,
            environment: $environment,
            appVersion: $appVersion,
        ));

        $response = new JsonResponse(['registered' => true]);
        $response->headers->setCookie(PushInstallationCookie::create($request, $installationId, $this->clock->now()));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * An APNs token is 32+ bytes in hex; an FCM registration token is ~150-200 characters of base64url and a colon (at
     * most 1024 here: the btree index on the token refuses rows past ~2.7 kB).
     */
    private static function isToken(PushPlatform $platform, string $token): bool
    {
        return match ($platform) {
            PushPlatform::Ios => preg_match('/^[0-9a-f]{64,200}$/', $token) === 1,
            PushPlatform::Android => preg_match('/^[A-Za-z0-9_:.-]{32,1024}$/', $token) === 1,
        };
    }
}
