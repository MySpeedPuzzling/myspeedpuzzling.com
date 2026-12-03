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
     * @return list<array{plan: string, appleProductId: string, googleProductId: string, googleBasePlanId: string, googleTrialOfferTag: string}>
     */
    public static function forBridge(): array
    {
        return [
            [
                'plan' => self::MONTHLY,
                'appleProductId' => AppStoreProducts::MONTHLY,
                'googleProductId' => GooglePlayProducts::PRODUCT_ID,
                'googleBasePlanId' => GooglePlayProducts::BASE_PLAN_MONTHLY,
                'googleTrialOfferTag' => GooglePlayProducts::TRIAL_OFFER_TAG,
            ],
            [
                'plan' => self::YEARLY,
                'appleProductId' => AppStoreProducts::YEARLY,
                'googleProductId' => GooglePlayProducts::PRODUCT_ID,
                'googleBasePlanId' => GooglePlayProducts::BASE_PLAN_YEARLY,
                'googleTrialOfferTag' => GooglePlayProducts::TRIAL_OFFER_TAG,
            ],
        ];
    }
}
