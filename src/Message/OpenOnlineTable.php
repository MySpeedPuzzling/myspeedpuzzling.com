<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * "Open a table" in the lounge of `scope` (docs/features/online-competitions/venue-parts.md §4 "Tables", "As built: F3"):
 * the person of the personal link opens a table named `name` (≤ 40 characters), open or "Knock first", and sits at it.
 * `tableId` is the page's (UUIDv7) - the same id again is the same table. Under the lounge's lock: at most 25 open tables.
 */
readonly final class OpenOnlineTable implements SerializedByLock
{
    public function __construct(
        public string $tableId,
        public string $competitionId,
        public string $scope,
        public string $roundId,
        public string $participantId,
        public string $name,
        public bool $knockFirst,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
