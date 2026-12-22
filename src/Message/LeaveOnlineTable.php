<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * The person leaves their table (or takes their knock back) in the lounge of `scope` - also what takes them away from a
 * table without their tap (solving again: LoungeSolvingAgain). A table nobody sits at any more closes 2 minutes later.
 * The handler answers the ids of the tables left (their video rooms: the caller takes the person out after the commit).
 */
readonly final class LeaveOnlineTable implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $participantId,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
