<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\AnnouncementModals;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\AnnouncementModal;
use SpeedPuzzling\Web\Value\GiftVoucherSeason;

/**
 * "The perfect gift for a puzzler doesn't exist… Oh wait, here it is" - gift vouchers announced once, web only like
 * every announcement modal (docs/features/gift-vouchers.md "Announcement modal"). Members too: they buy gifts as well.
 *
 * Every signed-in player who registered at least 3 days ago (a newcomer first gets to know the site - Jan 2026-12-14),
 * and only before Christmas (15 November - 20 December). Whoever has not seen it by then keeps their impression for next
 * year: outside the season, and for a newcomer, nothing is claimed. (The switch GIFT_VOUCHER_ANNOUNCEMENT that gated it
 * was removed 2026-12-10.)
 */
readonly final class GiftVoucherAnnouncementRule implements AnnouncementModalRule
{
    public const int MINIMUM_ACCOUNT_AGE_DAYS = 3;

    public function modal(): AnnouncementModal
    {
        return AnnouncementModal::GiftVoucher;
    }

    public function isEligible(PlayerProfile $viewer, DateTimeImmutable $now): bool
    {
        if ($viewer->registeredAt !== null && $viewer->registeredAt > $now->modify('-' . self::MINIMUM_ACCOUNT_AGE_DAYS . ' days')) {
            return false;
        }

        return GiftVoucherSeason::isBeforeChristmas($now);
    }
}
