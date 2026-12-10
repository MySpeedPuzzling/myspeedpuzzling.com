<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The membership months sold as a gift (docs/features/gift-vouchers.md). The ladder follows the yearly plan's
 * "pay 10, get 12": a gift is never cheaper per month than the yearly subscription, so buying vouchers for yourself
 * never undercuts it. Amounts are tax inclusive, in minor units, and must match the Stripe prices that
 * `myspeedpuzzling:stripe:sync-gift-voucher-prices` keeps under `lookupKey()`.
 */
enum GiftVoucherOffer: int
{
    case ThreeMonths = 3;
    case SixMonths = 6;
    case NineMonths = 9;
    case TwelveMonths = 12;

    public const int MAX_QUANTITY = 10;

    /** Redeemable for 3 years after the purchase (Jan, 2026-12-09) */
    public const int VALIDITY_MONTHS = 36;

    public const string STRIPE_METADATA_KEY = 'msp_purpose';
    public const string STRIPE_METADATA_VALUE = 'gift_voucher';

    public static function fromMonths(int $months): null|self
    {
        return self::tryFrom($months);
    }

    public function months(): int
    {
        return $this->value;
    }

    public function lookupKey(): string
    {
        return sprintf('gift_voucher_%dm', $this->value);
    }

    /**
     * Price in minor units (cents / haléře) - EUR and USD share the numbers like the subscription prices do
     */
    public function amount(GiftVoucherCurrency $currency): int
    {
        $monthly = $currency === GiftVoucherCurrency::Czk ? 15000 : 600;

        return (int) round($monthly * $this->paidMonths());
    }

    /**
     * How many months of the monthly price the buyer pays for
     */
    public function paidMonths(): float
    {
        return match ($this) {
            self::ThreeMonths => 3.0,
            self::SixMonths => 5.0,
            self::NineMonths => 7.5,
            self::TwelveMonths => 10.0,
        };
    }

    public function savesMoney(): bool
    {
        return $this->paidMonths() < $this->months();
    }
}
