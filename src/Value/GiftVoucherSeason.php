<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * When gift vouchers are announced (the one-time announcement modal, GiftVoucherAnnouncementRule): before Christmas,
 * 15 November - 24 December - a gift bought after Christmas Eve is no longer a Christmas present. The gift page and
 * the small "Buy a gift voucher" link on the membership page stay all year.
 */
final class GiftVoucherSeason
{
    public static function isBeforeChristmas(DateTimeImmutable $now): bool
    {
        $month = (int) $now->format('n');
        $day = (int) $now->format('j');

        return ($month === 12 && $day <= 24)
            || ($month === 11 && $day >= 15);
    }
}
