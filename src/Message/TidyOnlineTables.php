<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * Brings the rows of a lounge's tables to what the read rule says (LoungeTables): due tables closed and their seats
 * deleted, seats that no longer count deleted, a table nobody counts at any more marked empty (its 2 minutes start). Only
 * tidying - every page already reads it so. Asked by whoever reads the venue and finds something to tidy
 * (LoungeTablesTidy). The handler answers a TidiedOnlineTables: whom to take out of which table's video room.
 */
readonly final class TidyOnlineTables implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
