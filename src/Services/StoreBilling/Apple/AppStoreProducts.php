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

    /** The apps accept the same pattern (store-billing-bridge.md "Discounted versions") */
    private const string DISCOUNT_SUFFIX = '/\.d([1-9][0-9]?)\z/';

    public static function plan(string $productId): null|MembershipPlan
    {
        return match (preg_replace(self::DISCOUNT_SUFFIX, '', $productId)) {
            self::MONTHLY => MembershipPlan::Monthly,
            self::YEARLY => MembershipPlan::Yearly,
            default => null,
        };
    }

    /**
     * The percentage of a discounted product, null for a standard one
     */
    public static function discountPercent(string $productId): null|int
    {
        return preg_match(self::DISCOUNT_SUFFIX, $productId, $matches) === 1 ? (int) $matches[1] : null;
    }

    /**
     * `com.myspeedpuzzling.membership.monthly.d20` - each percentage in its own subscription group, so the App Store's
     * settings never offer it to a subscriber of another price (docs/features/mobile-apps/in-app-discounts.md)
     */
    public static function discounted(string $productId, int $percent): string
    {
        return sprintf('%s.d%d', $productId, $percent);
    }

    public static function isMembership(string $productId): bool
    {
        return self::plan($productId) !== null;
    }
}
