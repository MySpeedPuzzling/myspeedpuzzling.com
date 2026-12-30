<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;

/**
 * ChangeRegistrationAnswers for somebody without an account, by their personal link
 */
readonly final class ChangeGuestRegistrationAnswers implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $registrationId,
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
