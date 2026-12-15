<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What the in-app paywall does with the percentage voucher a player has ready (docs/features/mobile-apps/in-app-discounts.md).
 */
final readonly class InAppDiscount
{
    public function __construct(
        public int $percent,
        public InAppDiscountAvailability $availability,
    ) {
    }

    public function isOffered(): bool
    {
        return $this->availability === InAppDiscountAvailability::Offered;
    }

    /**
     * The player must not pay the full price because their app is too old to know the discounted products
     */
    public function needsAppUpdate(): bool
    {
        return $this->availability === InAppDiscountAvailability::AppUpdateNeeded;
    }
}
