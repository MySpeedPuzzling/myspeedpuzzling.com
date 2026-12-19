<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\Revenue\StripeSubscriptionFacts;

/**
 * The write of SyncRevenue for a batch of Stripe subscriptions - insert or overwrite each StripeSubscriptionRecord
 */
readonly final class RecordStripeSubscriptions
{
    /**
     * @param list<StripeSubscriptionFacts> $subscriptions
     */
    public function __construct(
        public array $subscriptions,
    ) {
    }
}
