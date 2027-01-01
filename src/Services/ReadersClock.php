<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeZone;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;

/**
 * The clock on the wall of whoever reads the page (docs/features/player-timezone.md "A clock time on a page"): their stored time
 * zone, else the main one of their country, else the one the site prints its dates in. What is rendered for somebody else
 * (a live chat message) takes of() with that person instead.
 */
readonly final class ReadersClock
{
    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    public function zone(): DateTimeZone
    {
        $reader = $this->retrieveLoggedUserProfile->getProfile();

        return self::of($reader?->timezone, $reader?->country);
    }

    public static function of(null|string $timezone, null|string $countryCode): DateTimeZone
    {
        return TimezoneIdentifier::clockOf($timezone, $countryCode) ?? new DateTimeZone(ResultDateFormatter::DISPLAY_TIMEZONE);
    }
}
