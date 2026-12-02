<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Security\AppleLoginAuthenticator;
use SpeedPuzzling\Web\Security\FacebookLoginAuthenticator;
use SpeedPuzzling\Web\Security\GoogleLoginAuthenticator;
use SpeedPuzzling\Web\Security\MicrosoftLoginAuthenticator;
use SpeedPuzzling\Web\Security\SocialLoginFailed;
use SpeedPuzzling\Web\Security\UserAccountProvider;
use SpeedPuzzling\Web\Services\Native\NativeAuthBinding;
use SpeedPuzzling\Web\Services\Native\NativeAuthHandoffStore;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Value\NativeAuthCallback;
use SpeedPuzzling\Web\Value\OauthProvider;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\SocialLoginFailureReason;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * The last step of the apps' social sign-in (docs/features/mobile-apps/social-sign-in.md): a Turbo form POST from the
 * `native-social-sign-in` controller in the app's WebView with what the system browser handed to the shell - a hand-off
 * token, or a failure code. Always answers a 303, like the password form: Turbo follows the redirect chain and the shell
 * gets the final URL proposed (e.g. the historical location that closes the sign-in modal and reloads the tab).
 * Failures land on /login with the same message the web shows (the session's authentication error, as
 * SocialLoginAuthenticator::onAuthenticationFailure() leaves it).
 *
 * A hand-off is honoured only when this WebView holds the verifier cookie it is bound to (NativeAuthBinding): a token
 * caught by another app, or an attacker's own token pushed to a victim, is refused. It is unexpired (two minutes), for
 * the provider the app says, and single-use. A wrong verifier does not burn the token, so whoever caught it cannot
 * spoil the real app's sign-in.
 *
 * The sign-in itself is the same as SocialRegisterConfirmController's: Security::login() with the provider's
 * authenticator (session migration, LoginSuccessEvent: audit row `social:<provider>`, last login, bot-trust cookie)
 * and the always-on remember-me badge. A WebView already signed in is never switched to another account.
 */
final class NativeAuthCompleteController extends AbstractController
{
    public function __construct(
        private readonly NativeAuthHandoffStore $handoffStore,
        private readonly UserAccountProvider $userAccountProvider,
        private readonly Security $security,
        private readonly ClockInterface $clock,
        private readonly RateLimiterFactoryInterface $nativeAuthCompleteIpLimiter,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'monolog.logger.native_auth')]
        private readonly LoggerInterface $nativeAuthLogger,
    ) {
    }

    #[Route(
        path: '/native/auth/complete',
        name: 'native_auth_complete',
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true],
        methods: ['POST'],
    )]
    public function __invoke(Request $request): Response
    {
        if (PlatformDetector::fromRequest($request)->isNativeApp() === false) {
            throw new NotFoundHttpException();
        }

        $provider = OauthProvider::tryFrom($request->request->getString('provider'));

        if ($provider === null) {
            throw new NotFoundHttpException();
        }

        if ($this->nativeAuthCompleteIpLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted() === false) {
            return $this->failure($request, $provider, SocialLoginFailureReason::ProviderError);
        }

        $token = $request->request->getString('token');

        if ($token === '') {
            // The sheet closed without a token: the user cancelled it (native), or the provider / our callback failed.
            // Only a known code is honoured - it selects one of our own messages, nothing of it is echoed
            $reason = SocialLoginFailureReason::tryFrom($request->request->getString('error'))
                ?? SocialLoginFailureReason::ProviderError;

            $this->nativeAuthLogger->info('Native sign-in ended without a token.', [
                'event' => 'complete_failed',
                'provider' => $provider->value,
                'platform' => PlatformDetector::fromRequest($request)->value,
                'reason_code' => $reason->value,
            ]);

            return $this->failure($request, $provider, $reason);
        }

        $handoff = $this->handoffStore->peek($token);

        if ($handoff === null || $handoff->provider !== $provider || $handoff->expiresAt <= $this->clock->now()) {
            return $this->failure($request, $provider, SocialLoginFailureReason::StateInvalid);
        }

        if (NativeAuthBinding::holds($request, $handoff->challenge) === false) {
            $this->logger->info('Native social sign-in hand-off refused: the verifier cookie does not match.', [
                'provider' => $provider->value,
            ]);

            return $this->failure($request, $provider, SocialLoginFailureReason::StateInvalid);
        }

        // Claimed in the meantime by a racing request of this same WebView
        if ($this->handoffStore->consume($token) === false) {
            return $this->failure($request, $provider, SocialLoginFailureReason::StateInvalid);
        }

        // Which callback carried the token in (counted: does the https callback reach the apps?)
        $this->nativeAuthLogger->info('Native sign-in hand-off completed.', [
            'event' => 'complete',
            'provider' => $provider->value,
            'platform' => PlatformDetector::fromRequest($request)->value,
            'callback' => ($handoff->callback ?? NativeAuthCallback::Scheme)->value,
        ]);

        if ($this->getUser() !== null) {
            return $this->redirectTo($request, $this->returnLocation($handoff->returnUrl));
        }

        if ($handoff->registrationToken !== null) {
            // Rule 4: the existing interstitial, inside the WebView (terms, newsletter, "I already have an account")
            return $this->redirectTo($request, $this->generateUrl('social_register_confirm', ['token' => $handoff->registrationToken]));
        }

        assert($handoff->userId !== null);

        try {
            $this->security->login(
                $this->userAccountProvider->loadUserByIdentifier($handoff->userId),
                authenticatorName: match ($provider) {
                    OauthProvider::Google => GoogleLoginAuthenticator::class,
                    OauthProvider::Microsoft => MicrosoftLoginAuthenticator::class,
                    OauthProvider::Facebook => FacebookLoginAuthenticator::class,
                    OauthProvider::Apple => AppleLoginAuthenticator::class,
                },
                firewallName: 'main',
                // Without the badge Security::login() skips the always-on remember-me
                badges: [new RememberMeBadge()],
            );
        } catch (AuthenticationException $exception) {
            // The account vanished (deleted in the last two minutes) or the user checker refused it
            $this->logger->info('Native social sign-in hand-off could not sign the account in.', [
                'exception' => $exception,
                'provider' => $provider->value,
            ]);

            return $this->failure($request, $provider, SocialLoginFailureReason::ProviderError);
        }

        return $this->redirectTo($request, $this->returnLocation($handoff->returnUrl));
    }

    private function returnLocation(null|string $returnUrl): string
    {
        // Validated again at the point of use (docs/features/return-url.md)
        return ReturnUrl::tryFrom($returnUrl)->path ?? $this->generateUrl('my_profile');
    }

    private function redirectTo(Request $request, string $location): RedirectResponse
    {
        $response = new RedirectResponse($location, Response::HTTP_SEE_OTHER);
        NativeAuthBinding::clearVerifierCookie($request, $response);

        return $response;
    }

    /**
     * Back to /login with the web's own copy for the reason, the page's ?return= kept (validated)
     */
    private function failure(Request $request, OauthProvider $provider, SocialLoginFailureReason $reason): RedirectResponse
    {
        $request->getSession()->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, new SocialLoginFailed($reason, $provider));

        $returnUrl = ReturnUrl::tryFrom($request->request->getString('return'));

        return $this->redirectTo(
            $request,
            $this->generateUrl('login', $returnUrl === null ? [] : ['return' => $returnUrl->path]),
        );
    }
}
