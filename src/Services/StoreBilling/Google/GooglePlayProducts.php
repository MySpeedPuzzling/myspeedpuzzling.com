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

    public static function plan(null|string $basePlanId): null|MembershipPlan
    {
        return match ($basePlanId) {
            self::BASE_PLAN_MONTHLY => MembershipPlan::Monthly,
            self::BASE_PLAN_YEARLY => MembershipPlan::Yearly,
            default => null,
        };
    }
}
