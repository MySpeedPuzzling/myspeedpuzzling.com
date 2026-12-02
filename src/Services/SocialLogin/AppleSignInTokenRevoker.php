<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\SocialLogin;

use SpeedPuzzling\Web\Value\OauthProvider;

/**
 * Revokes a Sign in with Apple refresh token at `https://appleid.apple.com/auth/revoke` (WP15; Apple asks apps that
 * offer Sign in with Apple to revoke the user's tokens when the account is deleted). The league Apple provider mints
 * the client secret with our key; nothing happens when Sign in with Apple is not configured.
 */
readonly class AppleSignInTokenRevoker
{
    public function __construct(
        private SocialLoginProviders $providers,
        private SocialLoginSettings $settings,
    ) {
    }

    /**
     * @throws \Throwable whatever the provider library or Apple answered - the caller decides it is never fatal
     */
    public function revoke(#[\SensitiveParameter] string $refreshToken): void
    {
        if ($this->settings->isAvailable(OauthProvider::Apple) === false) {
            return;
        }

        $provider = $this->providers->create(OauthProvider::Apple);
        assert($provider instanceof AppleProviderWithInlineKey);

        $provider->revokeAccessToken($refreshToken, 'refresh_token');
    }
}
