<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Services\Native\NativeAuthAppRedirect;
use SpeedPuzzling\Web\Services\Native\NativeAuthBinding;
use SpeedPuzzling\Web\Services\Native\NativeAuthCallbackPolicy;
use SpeedPuzzling\Web\Services\Native\NativeAuthHandoffStore;
use SpeedPuzzling\Web\Services\SocialLogin\SocialLoginProviders;
use SpeedPuzzling\Web\Services\SocialLogin\SocialLoginSettings;
use SpeedPuzzling\Web\Services\SocialLogin\SocialLoginStateStore;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\NativeAuthCallback;
use SpeedPuzzling\Web\Value\OauthFlowIntent;
use SpeedPuzzling\Web\Value\OauthFlowState;
use SpeedPuzzling\Web\Value\OauthProvider;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\SocialLoginFailureReason;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Step 2 of the apps' social sign-in (docs/features/mobile-apps/social-sign-in.md), opened by the shell in the SYSTEM
 * browser session (ASWebAuthenticationSession / Auth Tab): the same OAuth start as SocialLoginStartController, with
 * intent NativeHandoff and the WebView's challenge in the server-side state, so the shared callback hands the result to
 * the app instead of signing this browser in.
 *
 * Unlike the web start route it does not send signed-in visitors away: the system browser may well hold a web session
 * (Safari's cookies) - that session is irrelevant, the sign-in is for the app. Session-free like the web start route.
 */
final class NativeAuthStartController extends AbstractController
{
    public function __construct(
        private readonly SocialLoginSettings $socialLoginSettings,
        private readonly SocialLoginProviders $socialLoginProviders,
        private readonly SocialLoginStateStore $stateStore,
        private readonly RateLimiterFactoryInterface $nativeAuthIpLimiter,
        private readonly NativeAuthAppRedirect $appRedirect,
        private readonly NativeAuthCallbackPolicy $callbackPolicy,
        private readonly NativeAuthHandoffStore $handoffStore,
        #[Autowire(service: 'monolog.logger.native_auth')]
        private readonly LoggerInterface $nativeAuthLogger,
    ) {
    }

    #[Route(
        path: '/native/auth/{provider}/start',
        name: 'native_auth_start',
        // The system browser may hold a web session: its negotiated locale must not overwrite that player's language
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true, UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $provider): Response
    {
        $oauthProvider = OauthProvider::tryFrom($provider);

        if ($oauthProvider === null || $this->socialLoginSettings->isAvailable($oauthProvider) === false) {
            throw new NotFoundHttpException();
        }

        $challenge = $request->query->get('challenge');

        if (!NativeAuthBinding::isChallenge($challenge)) {
            throw new NotFoundHttpException();
        }

        assert(is_string($challenge));

        // The shell built this URL and says which callback it waits for: a claimed https URL or the custom scheme
        $callback = NativeAuthCallback::fromQueryValue($request->query->get('callback'));
        $platform = NativeAuthCallbackPolicy::systemBrowserPlatform($request);
        // A scheme start for a challenge `begin` asked to use https = the shell's own fallback (counted)
        $fallback = $callback === NativeAuthCallback::Scheme && $this->handoffStore->wasOfferedHttps($challenge);

        if ($callback === NativeAuthCallback::Scheme && $this->callbackPolicy->allowsScheme($request) === false) {
            // The custom scheme is closed on this platform (the downgrade): no redirect to it, ever - a page instead
            $this->nativeAuthLogger->info('Native sign-in refused the custom scheme.', [
                'event' => 'scheme_refused',
                'provider' => $oauthProvider->value,
                'platform' => $platform->value,
                'fallback' => $fallback,
            ]);

            $response = $this->render('native/auth_callback.html.twig', ['refused' => true]);
            $response->setStatusCode(Response::HTTP_FORBIDDEN);
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

            return $response;
        }

        if ($this->nativeAuthIpLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted() === false) {
            // Back to the app with a message instead of an empty page in the sign-in sheet
            return $this->appRedirect->to($callback, ['error' => SocialLoginFailureReason::ProviderError->value, 'provider' => $oauthProvider->value]);
        }

        $leagueProvider = $this->socialLoginProviders->create($oauthProvider);
        $authorizationUrl = $leagueProvider->getAuthorizationUrl(
            $this->socialLoginProviders->nativeAuthorizationOptions($oauthProvider),
        );

        $this->handoffStore->rememberMode($leagueProvider->getState(), $callback);
        $this->nativeAuthLogger->info('Native sign-in started.', [
            'event' => 'start',
            'provider' => $oauthProvider->value,
            'platform' => $platform->value,
            'callback' => $callback->value,
            'fallback' => $fallback,
        ]);

        $this->stateStore->storeState($leagueProvider->getState(), new OauthFlowState(
            provider: $oauthProvider,
            intent: OauthFlowIntent::NativeHandoff,
            pkceVerifier: $leagueProvider->getPkceCode(),
            // Validated here, before it enters the state, and again where it becomes a location (complete)
            returnUrl: ReturnUrl::tryFrom($request->query->getString('return'))?->path,
            nativeChallenge: $challenge,
        ));

        return new RedirectResponse($authorizationUrl);
    }
}
