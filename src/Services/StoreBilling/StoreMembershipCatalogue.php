<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling;

use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreProducts;
use SpeedPuzzling\Web\Services\StoreBilling\Google\GooglePlayProducts;

/**
 * The plans the paywall hands the `store-subscription` component in `connect` (H §15.1, `data-store-subscription-products-value`):
 * monthly first, the order the page shows them in. Prices never come from here - only the store's own `displayPrice`.
 */
final class StoreMembershipCatalogue
{
    public const string MONTHLY = 'monthly';
    public const string YEARLY = 'yearly';

    /**
     * One of the plans, or null - for a plan named in a URL (`?plan=`, an App Store purchase intent:
     * NativeMembershipOpenController), which only preselects it on the paywall.
     */
    public static function planOrNull(mixed $plan): null|string
    {
        return in_array($plan, [self::MONTHLY, self::YEARLY], true) ? $plan : null;
    }

    /**
     * The standard products first; with a discount the discounted ones after them - the page sells those and crosses the
     * standard price out.
     *
     * @return list<array{plan: string, appleProductId: string, googleProductId: string, googleBasePlanId: string, googleTrialOfferTag: string, discountPercent: null|int}>
     */
    public static function forBridge(null|int $discountPercent = null): array
    {
        $products = [];

        foreach ($discountPercent === null ? [null] : [null, $discountPercent] as $percent) {
            foreach (
                [
                [self::MONTHLY, AppStoreProducts::MONTHLY, GooglePlayProducts::BASE_PLAN_MONTHLY],
                [self::YEARLY, AppStoreProducts::YEARLY, GooglePlayProducts::BASE_PLAN_YEARLY],
                ] as [$plan, $appleProductId, $googleBasePlanId]
            ) {
                $products[] = [
                    'plan' => $plan,
                    'appleProductId' => $percent === null ? $appleProductId : AppStoreProducts::discounted($appleProductId, $percent),
                    'googleProductId' => GooglePlayProducts::PRODUCT_ID,
                    'googleBasePlanId' => $percent === null ? $googleBasePlanId : GooglePlayProducts::discounted($googleBasePlanId, $percent),
                    'googleTrialOfferTag' => GooglePlayProducts::TRIAL_OFFER_TAG,
                    'discountPercent' => $percent,
                ];
            }
        }

        return $products;
    }
}
