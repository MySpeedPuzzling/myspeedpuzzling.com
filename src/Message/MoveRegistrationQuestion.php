<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * One place up or down among the questions that are asked
 */
readonly final class MoveRegistrationQuestion implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $questionId,
        public bool $up,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
