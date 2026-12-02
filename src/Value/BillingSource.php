<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who bills a membership right now - picks the texts of the membership page and e-mails (H §10.4, §13.6).
 */
enum BillingSource: string
{
    case Stripe = 'stripe';
    case AppStore = 'app_store';
    case GooglePlay = 'google_play';
    case None = 'none';

    public function isStore(): bool
    {
        return $this === self::AppStore || $this === self::GooglePlay;
    }
}
