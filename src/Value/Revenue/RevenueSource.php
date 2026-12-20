<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Revenue;

use SpeedPuzzling\Web\Value\Platform;

/**
 * Where a payment of the revenue ledger came from (docs/features/revenue.md)
 */
enum RevenueSource: string
{
    case Stripe = 'stripe';
    case AppStore = 'app_store';
    case GooglePlay = 'google_play';

    public function platform(): Platform
    {
        return match ($this) {
            self::Stripe => Platform::Web,
            self::AppStore => Platform::Ios,
            self::GooglePlay => Platform::Android,
        };
    }
}
