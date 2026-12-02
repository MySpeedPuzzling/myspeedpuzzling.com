<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SensitiveParameter;

/**
 * An App Store / Google Play review demo account (docs/features/mobile-apps/releasing.md "Store review demo accounts"):
 * a verified account with a private player that stays out of every public list, created from the console with a
 * password hash made beforehand - nobody types the password into a form. Production and sandbox alike.
 */
readonly final class CreateReviewAccount
{
    public function __construct(
        public string $email,
        #[SensitiveParameter]
        public string $passwordHash,
        public string $name,
        public string $code,
        public string $locale,
        public null|string $country,
        /** null = never a member; in the past = a membership that has ended; year 2199+ = lifetime */
        public null|DateTimeImmutable $membershipEndsAt,
    ) {
    }
}
