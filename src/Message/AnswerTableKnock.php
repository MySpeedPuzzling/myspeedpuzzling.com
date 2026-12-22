<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * Somebody sitting at a table answers a knock (venue-parts.md §4 "Tables": "Anna would like to join" - any of them
 * answers): `letIn` = the knocker sits (while a seat is free), else the knock is gone. Under the lounge's lock.
 */
readonly final class AnswerTableKnock implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $roundId,
        public string $participantId,
        public string $tableId,
        public string $knockerId,
        public bool $letIn,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
