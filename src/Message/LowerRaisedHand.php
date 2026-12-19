<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * A host lowers a raised hand on the moderation page ("Lower", venue-parts.md §4 "Moderation", block 2) - logged.
 */
readonly final class LowerRaisedHand implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $participantId,
        public string $hostPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
