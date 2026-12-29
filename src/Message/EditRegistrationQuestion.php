<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;

/**
 * Its words, options, rounds and whether it has to be answered - never how people answer it: that is another question. The
 * answers follow a renamed option.
 */
readonly final class EditRegistrationQuestion implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $questionId,
        public RegistrationQuestionDraft $draft,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
