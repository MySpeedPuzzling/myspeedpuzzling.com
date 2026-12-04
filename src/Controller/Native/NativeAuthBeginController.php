<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Services\Native\NativeAuthBinding;
use SpeedPuzzling\Web\Services\Native\NativeAuthCallbackPolicy;
use SpeedPuzzling\Web\Services\Native\NativeAuthHandoffStore;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\SocialLogin\SocialLoginSettings;
use SpeedPuzzling\Web\Value\NativeAuthCallback;
use SpeedPuzzling\Web\Value\OauthProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Step 1 of the apps' social sign-in (docs/features/mobile-apps/social-sign-in.md), called by the `social-sign-in`
 * bridge component in the app's WebView: puts a fresh verifier into an HttpOnly cookie of this WebView and answers only
 * its challenge, which the shell passes to the start route in the system browser. Nothing is stored server-side.
 *
 * Apps only - a browser has nothing to hand off to. A forged request can at worst replace the visitor's own verifier
 * (aborting a sign-in in flight) and its answer is unreadable cross-origin.
 */
final class NativeAuthBeginController extends AbstractController
{
    public function __construct(
        private readonly SocialLoginSettings $socialLoginSettings,
        private readonly RateLimiterFactoryInterface $nativeAuthIpLimiter,
        private readonly NativeAuthCallbackPolicy $callbackPolicy,
        private readonly NativeAuthHandoffStore $handoffStore,
        #[Autowire(service: 'monolog.logger.native_auth')]
        private readonly LoggerInterface $nativeAuthLogger,
    ) {
    }

    #[Route(
        path: '/native/auth/{provider}/begin',
        name: 'native_auth_begin',
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $provider): Response
    {
        $oauthProvider = OauthProvider::tryFrom($provider);

        if (
            $oauthProvider === null
            || $this->socialLoginSettings->isAvailable($oauthProvider) === false
            || PlatformDetector::fromRequest($request)->isNativeApp() === false
        ) {
            throw new NotFoundHttpException();
        }

        if ($this->nativeAuthIpLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted() === false) {
            return new JsonResponse(['error' => 'rate_limited'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $verifier = NativeAuthBinding::newVerifier();
        $challenge = NativeAuthBinding::challengeOf($verifier);
        // Which callback the shell should use (social-sign-in.md, "Callback policy"): https only for a shell that
        // advertises it and only where the platform's switch is on. A shell from before ignores the field.
        $https = $this->callbackPolicy->offersHttps($request);

        if ($https) {
            $this->handoffStore->rememberHttpsOffer($challenge);
        }

        $this->nativeAuthLogger->info('Native sign-in begun.', [
            'event' => 'begin',
            'provider' => $oauthProvider->value,
            'platform' => PlatformDetector::fromRequest($request)->value,
            'offered' => ($https ? NativeAuthCallback::Https : NativeAuthCallback::Scheme)->value,
        ]);

        $response = new JsonResponse([
            'challenge' => $challenge,
            'callback' => ($https ? NativeAuthCallback::Https : NativeAuthCallback::Scheme)->value,
            // Whether `start` accepts the custom scheme on this platform: a shell switches to it after a cancelled https
            // attempt only when this is true (or absent - pages from before). Shells from before ignore the field
            'schemeFallback' => $this->callbackPolicy->offersSchemeFallback($request),
        ]);
        $response->headers->setCookie(NativeAuthBinding::verifierCookie($request, $verifier));

        return $response;
    }
}
