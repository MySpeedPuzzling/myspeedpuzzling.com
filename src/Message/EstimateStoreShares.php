<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * Work out tax and share of every kept store payment again (docs/features/revenue.md "Net") - after a rate or a share was
 * corrected in the code. Part of `myspeedpuzzling:revenue:sync --full`; what was paid stays as it is.
 */
readonly final class EstimateStoreShares implements SerializedByLock
{
    public function lockKey(): string
    {
        return 'revenue-ledger';
    }
}
