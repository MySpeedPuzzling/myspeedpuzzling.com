<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\ClientDevice;
use SpeedPuzzling\Web\Value\OauthProvider;

/**
 * Rule 4 of the settled account-linking rules (D13): no identity row, no email
 * match - create a fresh native account for the provider profile. Only
 * dispatched from the interstitial confirmation (never straight from the OAuth
 * callback - plan §Linking vs merging), and only after the provider proved the
 * profile: the caller owns that proof, the handler cannot check it.
 */
final readonly class RegisterWithOauthIdentity
{
    public function __construct(
        public OauthProvider $provider,
        public string $providerUserId,
        public string $email,
        public bool $emailVerified,
        public null|string $name,
        public null|string $locale,
        // Ticked "send me the newsletter" box - off unless the person asked for it
        public bool $newsletter = false,
        // Ticked "I agree to the Terms of service and the Privacy policy" (required by the forms)
        public bool $termsAccepted = false,
        // What the browser reported on the confirmation page (docs/features/player-timezone.md) - stored only when listed
        public null|string $timezone = null,
        /** Sign in with Apple: the refresh token of this authorization (WP15) */
        #[\SensitiveParameter]
        public null|string $appleRefreshToken = null,
        // The app or web device the form was sent from
        public null|ClientDevice $device = null,
    ) {
    }
}
