<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * "This is not me" of somebody named as a teammate in another person's registration
 */
readonly final class DeclineBeingNamed implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $playerId,
        // Whose registration names them
        public string $participantId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
