<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * Not asked any more, the answers stay - or asked again, after the others
 */
readonly final class PutRegistrationQuestionAside implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $questionId,
        public bool $aside = true,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
