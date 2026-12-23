<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;

/**
 * The organiser gives a waiting person a place in a round, notes their payment or checks them in (docs/features/
 * competitions-management/registration.md "Per round") - in one round, or without `roundId` in every round of theirs the
 * action fits (the participants sheet's "Mark paid").
 */
readonly final class ManageRoundRegistration implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $participantId,
        public RoundRegistrationAction $action,
        public null|string $roundId = null,
        // Taking back "paid": only what no place of theirs needs
        public bool $onlyPaidAhead = false,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
