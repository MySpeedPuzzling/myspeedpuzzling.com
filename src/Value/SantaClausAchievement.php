<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Entity\Player;

/**
 * The secret rule of the Santa Claus achievement (Jan 2026-12-10, docs/features/badges.md "Santa Claus"): a gift
 * voucher bought in December - any day of it, in the buyer's own time zone (else their country's main zone, else
 * UTC). Once for ever: a single-tier achievement, never taken away (a refund keeps it). The catalogue only hints at it.
 */
final class SantaClausAchievement
{
    public const int MONTH = 12;

    public static function earnedBy(Player $buyer, DateTimeImmutable $paidAt): bool
    {
        return (int) $paidAt->setTimezone(self::zoneOf($buyer))->format('n') === self::MONTH;
    }

    private static function zoneOf(Player $player): DateTimeZone
    {
        if ($player->timezone !== null && TimezoneIdentifier::isListed($player->timezone)) {
            return new DateTimeZone($player->timezone);
        }

        return new DateTimeZone(CountryCode::fromCode($player->country)?->defaultTimezone() ?? 'UTC');
    }
}
