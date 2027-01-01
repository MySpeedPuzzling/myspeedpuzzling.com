<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;

/**
 * Somebody registered without an account changes their rounds by their personal link (docs/features/
 * competitions-management/registration.md "Without an account"). A round of theirs named in neither list stays as it is.
 */
readonly final class ChangeGuestRegistration implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $registrationId,
        /** @var list<string> */
        public array $addRoundIds = [],
        /** @var list<string> */
        public array $cancelRoundIds = [],
        public null|string $divisionId = null,
        /** @var list<string> payments they were told go with what they give back (ChooseRegistrationRounds) */
        public array $releasedPayments = [],
        // They were told that without a round their registration ends, and said yes
        public bool $mayEnd = false,
        // To the organiser's own questions that come with a round they add
        public RegistrationOwnAnswers $ownAnswers = new RegistrationOwnAnswers(),
        // RegistrationAnswers::$teams of the rounds they add
        public RegistrationOwnAnswers $teams = new RegistrationOwnAnswers(),
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
