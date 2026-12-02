<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling\Apple;

use SpeedPuzzling\Web\Value\MembershipPlan;

/**
 * The App Store product ids of membership (H §19 Apple step 6) - permanent, never reusable, part of the native contract
 * (V1-PLAN §5.3). Subscription group "Membership", yearly ranked above monthly.
 */
final class AppStoreProducts
{
    public const string MONTHLY = 'com.myspeedpuzzling.membership.monthly';
    public const string YEARLY = 'com.myspeedpuzzling.membership.yearly';

    public static function plan(string $productId): null|MembershipPlan
    {
        return match ($productId) {
            self::MONTHLY => MembershipPlan::Monthly,
            self::YEARLY => MembershipPlan::Yearly,
            default => null,
        };
    }

    public static function isMembership(string $productId): bool
    {
        return self::plan($productId) !== null;
    }
}
