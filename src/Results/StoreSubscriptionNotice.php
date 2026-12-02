<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreSubscriptionConflict;

/**
 * A store subscription of the player that does not write their membership (GetStoreSubscriptionNotices): a purchase
 * waiting for approval, or a second paid subscription.
 */
readonly final class StoreSubscriptionNotice
{
    public function __construct(
        public StoreKind $store,
        public bool $pending,
        public null|StoreSubscriptionConflict $conflict,
    ) {
    }

    /**
     * The player pays for this one next to the subscription that gives them membership
     */
    public function isSecondPaidSubscription(): bool
    {
        return $this->pending === false && $this->conflict !== null;
    }
}
