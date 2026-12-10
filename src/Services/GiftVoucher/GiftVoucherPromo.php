<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\GiftVoucher;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\IsHintDismissed;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\GiftVoucherSeason;
use SpeedPuzzling\Web\Value\HintType;

/**
 * The lava-lamp gift promo card (docs/features/gift-vouchers.md "Promo card", switch GIFT_PROMO in
 * docs/features/feature_flags.md): `admins` (default) = admins only, `everyone` = every signed-in player, anything
 * else = nobody. The single decision point; the templates add "web only" (no purchase in the apps).
 */
readonly final class GiftVoucherPromo
{
    public const string HOME = 'home';
    public const string PROFILE = 'profile';
    public const string MEMBERSHIP = 'membership';

    public function __construct(
        private IsHintDismissed $isHintDismissed,
        private ClockInterface $clock,
        private string $giftVoucherPromo,
    ) {
    }

    /**
     * Whether the promo card has replaced the old membership-page strip for this player (released to them)
     */
    public function isReleasedTo(PlayerProfile $viewer): bool
    {
        return match ($this->giftVoucherPromo) {
            'everyone' => true,
            'admins' => $viewer->isAdmin,
            default => false,
        };
    }

    public function isShownTo(null|PlayerProfile $viewer, string $placement): bool
    {
        if ($viewer === null || $this->isReleasedTo($viewer) === false) {
            return false;
        }

        $now = $this->clock->now();
        $inSeason = $placement === self::MEMBERSHIP
            ? GiftVoucherSeason::isOn($now)
            : GiftVoucherSeason::isBeforeChristmas($now);

        if ($inSeason === false) {
            return false;
        }

        return ($this->isHintDismissed)($viewer->playerId, HintType::GiftVoucherPromo) === false;
    }
}
