<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Value\InAppDiscount;
use SpeedPuzzling\Web\Value\InAppDiscountAvailability;
use SpeedPuzzling\Web\Value\Platform;

/**
 * Which discount the in-app paywall shows (docs/features/mobile-apps/in-app-discounts.md). Display only: who really gets
 * a discounted membership is decided by StoreDiscountAuthorization when the purchase arrives, never by what a page showed.
 */
final readonly class InAppDiscounts
{
    /** The first app version that knows discounted products (docs/features/mobile-apps/store-billing-bridge.md) */
    public const string MINIMUM_APP_VERSION = '1.1.0';

    public function __construct(
        private StoreBillingSettings $settings,
        private StoreDiscountAuthorization $discountAuthorization,
    ) {
    }

    public function forPlayer(Player $player, Platform $platform, null|string $appVersion, DateTimeImmutable $now): null|InAppDiscount
    {
        $voucher = $this->discountAuthorization->voucherOf($player, $now);

        if ($voucher === null || $voucher->percentageDiscount === null) {
            return null;
        }

        $sold = in_array($voucher->percentageDiscount, $this->settings->discountsIn($platform), true)
            || $this->settings->previewsDiscounts($player->id->toString());

        $availability = match (true) {
            $sold === false => InAppDiscountAvailability::NotInThisStore,
            $appVersion === null || version_compare($appVersion, self::MINIMUM_APP_VERSION, '<') => InAppDiscountAvailability::AppUpdateNeeded,
            default => InAppDiscountAvailability::Offered,
        };

        return new InAppDiscount($voucher->percentageDiscount, $availability);
    }
}
