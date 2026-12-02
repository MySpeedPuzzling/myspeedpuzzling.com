<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\SocialProviderUnavailable;
use SpeedPuzzling\Web\Message\RecordAuthAuditEvent;
use SpeedPuzzling\Web\Security\SocialLoginFailed;
use SpeedPuzzling\Web\Security\SocialRegistrationRequired;
use SpeedPuzzling\Web\Services\AuthAuditRecorder;
use SpeedPuzzling\Web\Services\SocialLogin\SocialAccountResolver;
use SpeedPuzzling\Web\Services\SocialLogin\SocialProfileFetcher;
use SpeedPuzzling\Web\Value\AuthAuditEventType;
use SpeedPuzzling\Web\Value\NativeAuthHandoff;
use SpeedPuzzling\Web\Value\OauthFlowState;
use SpeedPuzzling\Web\Value\OauthProvider;
use SpeedPuzzling\Web\Value\SocialLoginFailureReason;
use SpeedPuzzling\Web\Value\SocialUserProfile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The OAuth callback of a sign-in started by one of the apps (intent NativeHandoff), running in the system browser
 * (docs/features/mobile-apps/social-sign-in.md). The same code exchange and the same account rules 1-4 as the web
 * authenticators - but the browser is never signed in: the result becomes a single-use hand-off bound to the app
 * WebView's verifier, and the browser is sent to the app's custom scheme, which closes the sign-in sheet.
 *
 * Every outcome leaves the sheet: failures travel as a SocialLoginFailureReason code (the app maps it back with
 * tryFrom(), never echoes text) and are audited like the web ones (the web gets that from LoginFailureEvent, which no
 * authenticator fires here).
 */
final readonly class NativeSocialSignInCallback
{
    public function __construct(
        private SocialProfileFetcher $profileFetcher,
        private SocialAccountResolver $accountResolver,
        private NativeAuthHandoffStore $handoffStore,
        private AuthAuditRecorder $authAuditRecorder,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Request $request, OauthProvider $provider, OauthFlowState $flowState): Response
    {
        $challenge = $flowState->nativeChallenge;

        if ($challenge === null || !NativeAuthBinding::isChallenge($challenge)) {
            // The start route never stores one without it - fail closed
            return $this->failure($request, $provider, SocialLoginFailureReason::StateInvalid);
        }

        $providerError = $request->query->get('error') ?? $request->request->get('error');

        if (is_string($providerError) && $providerError !== '') {
            $reason = SocialLoginFailureReason::fromProviderError($providerError);

            if ($reason === SocialLoginFailureReason::ProviderError) {
                $this->logger->info('Social login provider returned an error.', [
                    'provider' => $provider->value,
                    'provider_error' => mb_substr($providerError, 0, 64),
                    'native' => true,
                ]);
            }

            return $this->failure($request, $provider, $reason);
        }

        $code = $request->query->get('code') ?? $request->request->get('code');

        if (!is_string($code) || $code === '') {
            return $this->failure($request, $provider, SocialLoginFailureReason::CodeMissing);
        }

        try {
            $profile = $this->profileFetcher->fetch($provider, $code, $flowState->pkceVerifier, self::appleUserPayload($request, $provider));
        } catch (SocialProviderUnavailable $exception) {
            $this->logger->warning('Social login provider temporarily unavailable.', [
                'exception' => $exception,
                'provider' => $provider->value,
                'provider_error' => $exception->providerError,
                'native' => true,
            ]);

            return $this->failure($request, $provider, SocialLoginFailureReason::ProviderUnavailable);
        } catch (\Throwable $exception) {
            $this->logger->error('Social login code exchange failed.', [
                'exception' => $exception,
                'provider' => $provider->value,
                'native' => true,
            ]);

            return $this->failure($request, $provider, SocialLoginFailureReason::CodeExchangeFailed);
        }

        try {
            $userAccount = $this->accountResolver->resolve($profile, $request->getLocale());
            $handoff = new NativeAuthHandoff(
                provider: $provider,
                challenge: $challenge,
                expiresAt: $this->expiresAt(),
                userId: $userAccount->userId,
                returnUrl: $flowState->returnUrl,
            );
        } catch (SocialRegistrationRequired $registration) {
            // Rule 4: the interstitial runs in the app's WebView after the hand-off, where its cookies belong
            $handoff = new NativeAuthHandoff(
                provider: $provider,
                challenge: $challenge,
                expiresAt: $this->expiresAt(),
                registrationToken: $registration->registrationToken,
            );
        } catch (SocialLoginFailed $failure) {
            return $this->failure($request, $provider, $failure->reason, $profile);
        }

        $token = $this->handoffStore->issue($handoff);

        return self::toApp(['token' => $token]);
    }

    private function failure(
        Request $request,
        OauthProvider $provider,
        SocialLoginFailureReason $reason,
        null|SocialUserProfile $profile = null,
    ): Response {
        $this->logger->info('Native social sign-in failed.', [
            'provider' => $provider->value,
            'reason_code' => $reason->value,
        ]);

        $this->authAuditRecorder->record(new RecordAuthAuditEvent(
            eventType: AuthAuditEventType::LoginFailure,
            email: $profile?->email,
            authenticator: $provider->authenticatorLabel(),
            ipAddress: $request->getClientIp(),
            userAgent: $request->headers->get('User-Agent'),
            metadata: ['reason' => SocialLoginFailed::class, 'code' => $reason->value, 'native' => true],
        ));

        return self::toApp(['error' => $reason->value, 'provider' => $provider->value]);
    }

    /**
     * @param array<string, string> $query
     */
    private static function toApp(array $query): Response
    {
        // 303: Apple's callback is a POST; the custom scheme is fetched with a GET either way
        $response = new RedirectResponse(NativeAuthBinding::callbackUrl($query), Response::HTTP_SEE_OTHER);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    private function expiresAt(): \DateTimeImmutable
    {
        return $this->clock->now()->modify('+' . NativeAuthHandoffStore::TTL_SECONDS . ' seconds');
    }

    private static function appleUserPayload(Request $request, OauthProvider $provider): null|string
    {
        if ($provider !== OauthProvider::Apple) {
            return null;
        }

        $user = $request->request->get('user');

        return is_string($user) && $user !== '' ? $user : null;
    }
}
