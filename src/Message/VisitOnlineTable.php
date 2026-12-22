<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * A host visits a table (`visit` true) or leaves it (venue-parts.md §4 "Moderation" 7 "Tables with Visit"): **written
 * before the host gets the table's key**, so the table sees "A moderator is here" before the host can hear anything - no
 * silent listening. Not one of the 8 seats. Logged. Under the lounge's lock.
 */
readonly final class VisitOnlineTable implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $tableId,
        public string $hostPlayerId,
        public bool $visit = true,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
