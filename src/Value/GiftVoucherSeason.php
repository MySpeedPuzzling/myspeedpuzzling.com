<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * When the membership page shows the "perfect gift for a puzzler" strip (Jan, 2026-12-09): the Christmas season,
 * 15 November - 6 January. The small "Buy a gift voucher" button stays all year.
 */
final class GiftVoucherSeason
{
    public static function isOn(DateTimeImmutable $now): bool
    {
        $month = (int) $now->format('n');
        $day = (int) $now->format('j');

        return $month === 12
            || ($month === 11 && $day >= 15)
            || ($month === 1 && $day <= 6);
    }

    /**
     * Home and the own profile show the gift promo card only before Christmas (15 November - 24 December): a gift
     * bought after Christmas Eve is no longer a Christmas present - the membership page keeps the whole season
     */
    public static function isBeforeChristmas(DateTimeImmutable $now): bool
    {
        $month = (int) $now->format('n');
        $day = (int) $now->format('j');

        return ($month === 12 && $day <= 24)
            || ($month === 11 && $day >= 15);
    }
}
