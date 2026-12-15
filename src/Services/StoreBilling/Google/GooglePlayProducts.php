<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling\Google;

use SpeedPuzzling\Web\Value\MembershipPlan;

/**
 * The Play subscription of membership (H §19 Google step 9) - product `membership` with base plans `monthly` and
 * `yearly`, the trial offer tagged `trial`; permanent, part of the native contract (V1-PLAN §5.3).
 */
final class GooglePlayProducts
{
    public const string PRODUCT_ID = 'membership';
    public const string BASE_PLAN_MONTHLY = 'monthly';
    public const string BASE_PLAN_YEARLY = 'yearly';
    public const string TRIAL_OFFER_TAG = 'trial';

    /** The apps accept the same pattern (store-billing-bridge.md "Discounted versions") */
    private const string DISCOUNT_SUFFIX = '/\.d([1-9][0-9]?)\z/';

    public static function plan(string $productId, null|string $basePlanId): null|MembershipPlan
    {
        if (self::isMembership($productId) === false) {
            return null;
        }

        return match ($basePlanId) {
            self::BASE_PLAN_MONTHLY => MembershipPlan::Monthly,
            self::BASE_PLAN_YEARLY => MembershipPlan::Yearly,
            default => null,
        };
    }

    public static function isMembership(string $productId): bool
    {
        return preg_replace(self::DISCOUNT_SUFFIX, '', $productId) === self::PRODUCT_ID;
    }

    /**
     * The percentage of a discounted subscription, null for the standard one
     */
    public static function discountPercent(string $productId): null|int
    {
        return preg_match(self::DISCOUNT_SUFFIX, $productId, $matches) === 1 ? (int) $matches[1] : null;
    }

    /**
     * `membership.d20` - a Play subscription of its own with the same base plans, never base plans of `membership`: Play
     * may offer a subscriber the other base plans of their subscription (docs/features/mobile-apps/in-app-discounts.md)
     */
    public static function discounted(int $percent): string
    {
        return sprintf('%s.d%d', self::PRODUCT_ID, $percent);
    }
}
