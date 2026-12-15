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
    private const string DISCOUNT_SUFFIX = '/-d([1-9][0-9]?)\z/';

    public static function plan(null|string $basePlanId): null|MembershipPlan
    {
        return match (preg_replace(self::DISCOUNT_SUFFIX, '', $basePlanId ?? '')) {
            self::BASE_PLAN_MONTHLY => MembershipPlan::Monthly,
            self::BASE_PLAN_YEARLY => MembershipPlan::Yearly,
            default => null,
        };
    }

    /**
     * The percentage of a discounted base plan, null for a standard one
     */
    public static function discountPercent(null|string $basePlanId): null|int
    {
        return preg_match(self::DISCOUNT_SUFFIX, $basePlanId ?? '', $matches) === 1 ? (int) $matches[1] : null;
    }

    /**
     * `monthly-d20` (docs/features/mobile-apps/in-app-discounts.md)
     */
    public static function discounted(string $basePlanId, int $percent): string
    {
        return sprintf('%s-d%d', $basePlanId, $percent);
    }
}
