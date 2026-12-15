<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The app store that bills a store subscription (docs/features/mobile-apps/research/H-billing-verification.md §10.2).
 */
enum StoreKind: string
{
    case AppStore = 'app_store';
    case GooglePlay = 'google_play';

    /**
     * The store's own name - a brand, the same in every language
     */
    public function brandName(): string
    {
        return match ($this) {
            self::AppStore => 'App Store',
            self::GooglePlay => 'Google Play',
        };
    }

    /**
     * Where a subscriber manages or cancels the subscription (H §13.2) - outside our site, opened in the browser or the
     * store app
     */
    public function managementUrl(): string
    {
        return match ($this) {
            self::AppStore => 'https://apps.apple.com/account/subscriptions',
            // The list, not one product: a discounted membership is a subscription of its own (GooglePlayProducts::discounted())
            self::GooglePlay => 'https://play.google.com/store/account/subscriptions',
        };
    }

    public function billingSource(): BillingSource
    {
        return match ($this) {
            self::AppStore => BillingSource::AppStore,
            self::GooglePlay => BillingSource::GooglePlay,
        };
    }
}
