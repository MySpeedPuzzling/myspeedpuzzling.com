<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Services\Native\NativeAuthBinding;
use SpeedPuzzling\Web\Value\NativeAuthCallback;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\SocialLogin\SocialLoginSettings;
use SpeedPuzzling\Web\Value\OauthProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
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
        private readonly bool $nativeAuthHttpsCallback,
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

        $response = new JsonResponse([
            'challenge' => NativeAuthBinding::challengeOf($verifier),
            // Which callback the shell should ask for (social-sign-in.md, "Verified https callback"): it uses https only
            // where it can receive it and falls back to the custom scheme otherwise. A shell from before ignores it.
            'callback' => $this->nativeAuthHttpsCallback ? NativeAuthCallback::Https->value : NativeAuthCallback::Scheme->value,
        ]);
        $response->headers->setCookie(NativeAuthBinding::verifierCookie($request, $verifier));

        return $response;
    }
}
