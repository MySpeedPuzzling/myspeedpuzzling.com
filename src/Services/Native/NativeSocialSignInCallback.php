<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\SocialProviderUnavailable;
use SpeedPuzzling\Web\Message\RecordAuthAuditEvent;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Security\SocialLoginFailed;
use SpeedPuzzling\Web\Security\SocialRegistrationRequired;
use SpeedPuzzling\Web\Services\AuthAuditRecorder;
use SpeedPuzzling\Web\Services\SocialLogin\SocialAccountResolver;
use SpeedPuzzling\Web\Services\SocialLogin\SocialProfileFetcher;
use SpeedPuzzling\Web\Value\AuthAuditEventType;
use SpeedPuzzling\Web\Value\NativeAuthCallback;
use SpeedPuzzling\Web\Value\NativeAuthPendingConfirmation;
use SpeedPuzzling\Web\Value\OauthFlowState;
use SpeedPuzzling\Web\Value\OauthProvider;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\SocialLoginFailureReason;
use SpeedPuzzling\Web\Value\SocialUserProfile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The OAuth callback of a sign-in started by one of the apps (intent NativeHandoff), running in the system browser
 * (docs/features/mobile-apps/social-sign-in.md). The same code exchange and the same account rules 1-4 as the web
 * authenticators - but the browser is never signed in: the result becomes a single-use hand-off bound to the app
 * WebView's verifier, and the browser is sent to the app's callback (the claimed https URL or the custom scheme,
 * NativeAuthCallback), which closes the sign-in sheet.
 *
 * A success does not mint the hand-off here: it is parked as a pending confirmation and the browser is sent to our own
 * confirmation page (NativeAuthConfirmController) - only the player's Continue there mints the token. An app that starts
 * the flow by itself would otherwise get a signed-in account without a single click of the player (the provider often
 * answers silently when its user is signed in there already).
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
        private GetPlayerProfile $getPlayerProfile,
        private UrlGeneratorInterface $urlGenerator,
        private NativeAuthAppRedirect $appRedirect,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Request $request, OauthProvider $provider, OauthFlowState $flowState, string $oauthState): Response
    {
        // How the shell wants the result back - chosen at the start, kept by the OAuth state (NativeAuthHandoffStore)
        $callback = $this->handoffStore->modeFor($oauthState);

        $challenge = $flowState->nativeChallenge;

        if ($challenge === null || !NativeAuthBinding::isChallenge($challenge)) {
            // The start route never stores one without it - fail closed
            return $this->failure($request, $callback, $provider, SocialLoginFailureReason::StateInvalid);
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

            return $this->failure($request, $callback, $provider, $reason);
        }

        $code = $request->query->get('code') ?? $request->request->get('code');

        if (!is_string($code) || $code === '') {
            return $this->failure($request, $callback, $provider, SocialLoginFailureReason::CodeMissing);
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

            return $this->failure($request, $callback, $provider, SocialLoginFailureReason::ProviderUnavailable);
        } catch (\Throwable $exception) {
            $this->logger->error('Social login code exchange failed.', [
                'exception' => $exception,
                'provider' => $provider->value,
                'native' => true,
            ]);

            return $this->failure($request, $callback, $provider, SocialLoginFailureReason::CodeExchangeFailed);
        }

        try {
            $userAccount = $this->accountResolver->resolve($profile, $request->getLocale());
            $pending = new NativeAuthPendingConfirmation(
                provider: $provider,
                challenge: $challenge,
                expiresAt: $this->clock->now()->modify('+' . NativeAuthHandoffStore::CONFIRMATION_TTL_SECONDS . ' seconds'),
                csrfNonce: NativeAuthBinding::newCsrfNonce(),
                userId: $userAccount->userId,
                returnUrl: $flowState->returnUrl,
                displayName: $this->displayNameOf($userAccount->userId),
                maskedEmail: NativeAuthPendingConfirmation::maskEmail($userAccount->email),
                callback: $callback,
            );
        } catch (SocialRegistrationRequired $registration) {
            // Rule 4: the interstitial runs in the app's WebView after the hand-off, where its cookies belong
            $pending = new NativeAuthPendingConfirmation(
                provider: $provider,
                challenge: $challenge,
                expiresAt: $this->clock->now()->modify('+' . NativeAuthHandoffStore::CONFIRMATION_TTL_SECONDS . ' seconds'),
                csrfNonce: NativeAuthBinding::newCsrfNonce(),
                registrationToken: $registration->registrationToken,
                maskedEmail: NativeAuthPendingConfirmation::maskEmail($profile->email),
                callback: $callback,
            );
        } catch (SocialLoginFailed $failure) {
            return $this->failure($request, $callback, $provider, $failure->reason, $profile);
        }

        $id = $this->handoffStore->parkConfirmation($pending);

        // 303: Apple's callback is a POST; the confirmation page is a GET
        $response = new RedirectResponse(
            // The mode rides in the URL too, for the one exit that has no pending sign-in to read it from (expired)
            $this->urlGenerator->generate('native_auth_confirm', [
                'provider' => $provider->value,
                'callback' => $callback->value,
            ]),
            Response::HTTP_SEE_OTHER,
        );
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->setCookie(NativeAuthBinding::confirmationCookie($request, $id, NativeAuthHandoffStore::CONFIRMATION_TTL_SECONDS));

        return $response;
    }

    private function displayNameOf(string $userId): null|string
    {
        try {
            $player = $this->getPlayerProfile->byUserId($userId);
        } catch (PlayerNotFound) {
            return null;
        }

        return PlayerDisplayName::of($player->playerName, $player->code);
    }

    private function failure(
        Request $request,
        NativeAuthCallback $callback,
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

        return $this->appRedirect->to($callback, ['error' => $reason->value, 'provider' => $provider->value]);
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
