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
 * Switch GIFT_VOUCHER_ANNOUNCEMENT (docs/features/feature_flags.md): `off` (default) = nobody, `admins` = admins only,
 * `everyone` = every signed-in player; anything else = nobody. And only before Christmas (15 November - 24 December):
 * a gift bought after Christmas Eve is no longer a Christmas present, and whoever has not seen it by then keeps their
 * impression for next year. While nobody is let in nothing is claimed.
 */
readonly final class GiftVoucherAnnouncementRule implements AnnouncementModalRule
{
    public function __construct(
        private string $giftVoucherAnnouncementMode,
    ) {
    }

    public function modal(): AnnouncementModal
    {
        return AnnouncementModal::GiftVoucher;
    }

    public function isEligible(PlayerProfile $viewer, DateTimeImmutable $now): bool
    {
        $switchedOn = match ($this->giftVoucherAnnouncementMode) {
            'everyone' => true,
            'admins' => $viewer->isAdmin,
            default => false,
        };

        return $switchedOn && GiftVoucherSeason::isBeforeChristmas($now);
    }
}
