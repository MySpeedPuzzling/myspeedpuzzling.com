<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RegistrationQuestionPreset;

/**
 * A question of the organiser's own in the registration of their event (registration.md "Own questions"), after the others
 */
readonly final class AddRegistrationQuestion implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public UuidInterface $questionId,
        public RegistrationQuestionKind $kind,
        public RegistrationQuestionDraft $draft,
        public null|RegistrationQuestionPreset $preset = null,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
