<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;

/**
 * Somebody registered with their account changes what they answered to the organiser's own questions. Only questions that are in
 * $answers change; an empty one takes the answer back.
 */
readonly final class ChangeRegistrationAnswers implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $playerId,
        public RegistrationOwnAnswers $answers,
        // As their page showed them: what they left alone stays what it is now
        public RegistrationOwnAnswers $shownAnswers,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
