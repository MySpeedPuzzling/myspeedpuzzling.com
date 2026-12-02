<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The reconcile warned about these ledger rows (unacknowledged, unmapped or pending for 48 hours) - each is warned
 * about once (review S6).
 */
readonly final class MarkStoreSubscriptionsWarned
{
    /**
     * @param list<string> $storeSubscriptionIds
     */
    public function __construct(
        public array $storeSubscriptionIds,
    ) {
    }
}
