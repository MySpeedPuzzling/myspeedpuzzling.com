<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\WholeTeamActor;

/**
 * Somebody gives their place in a pair or team back that another person registered: it stays the team's (docs/features/
 * competitions-management/registration.md "One person registers the whole pair or team").
 */
readonly final class LeaveWholeTeam implements SerializedByLock
{
    public function __construct(
        public WholeTeamActor $actor,
        // The captain leaves the team to them (participant id)
        public null|string $nextCaptainId = null,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->actor->competitionId);
    }
}
