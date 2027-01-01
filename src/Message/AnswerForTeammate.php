<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\WholeTeamActor;

/**
 * The captain answers the organisers' own questions for somebody who has not taken their place yet (docs/features/
 * competitions-management/registration.md "One person registers the whole pair or team").
 */
readonly final class AnswerForTeammate implements SerializedByLock
{
    public function __construct(
        public WholeTeamActor $actor,
        public string $participantId,
        public RegistrationOwnAnswers $answers,
        // As the page showed them: what was left alone stays what it is now
        public RegistrationOwnAnswers $shownAnswers,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->actor->competitionId);
    }
}
