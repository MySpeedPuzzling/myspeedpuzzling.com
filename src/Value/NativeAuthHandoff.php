<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a social sign-in proved in the system browser, waiting (cache, single-use, two minutes) for the app's WebView to
 * claim it at /native/auth/complete (docs/features/mobile-apps/social-sign-in.md). Exactly one of `userId` (rules 1-3:
 * sign this account in) and `registrationToken` (rule 4: the parked profile awaiting the interstitial) is set.
 *
 * `challenge` binds it to the verifier cookie of the WebView that started the flow: the token alone, which travels
 * through the custom scheme, is worth nothing.
 */
final readonly class NativeAuthHandoff
{
    public function __construct(
        public OauthProvider $provider,
        public string $challenge,
        public \DateTimeImmutable $expiresAt,
        public null|string $userId = null,
        public null|string $registrationToken = null,
        // Validated by ReturnUrl at the start route, validated again at complete (the point of use)
        public null|string $returnUrl = null,
        // Which callback carried the token to the app - counted at `complete` (native_auth log channel)
        public null|NativeAuthCallback $callback = null,
    ) {
        if (($userId === null) === ($registrationToken === null)) {
            throw new \InvalidArgumentException('A native hand-off carries either an account or a parked registration.');
        }
    }
}
