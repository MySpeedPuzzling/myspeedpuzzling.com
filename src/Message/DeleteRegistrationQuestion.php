<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * With every answer to it: only a question put aside before
 */
readonly final class DeleteRegistrationQuestion implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $questionId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
