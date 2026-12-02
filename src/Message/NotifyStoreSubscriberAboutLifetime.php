<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\StoreKind;

/**
 * A lifetime voucher was claimed by a player whose membership an in-app store still bills (review S1, H §13.4): we
 * cannot stop the store's billing - the e-mail tells them to cancel the subscription there. Dispatched after the claim
 * committed.
 */
readonly final class NotifyStoreSubscriberAboutLifetime
{
    public function __construct(
        public string $playerId,
        public StoreKind $store,
    ) {
    }
}
