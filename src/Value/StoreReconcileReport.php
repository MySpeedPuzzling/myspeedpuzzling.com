<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What one store reconcile did (ReconcileStoreSubscriptions) - printed by the console command.
 */
final readonly class StoreReconcileReport
{
    public function __construct(
        public int $synced,
        public int $syncFailed,
        /** Apple notifications from the history that we had not processed yet */
        public int $historyCaughtUp,
        /** false: the App Store Server API is not configured or did not answer - the history was not read */
        public bool $historyRead,
        public int $unacknowledged,
        public int $unmapped,
        public int $pending,
    ) {
    }
}
