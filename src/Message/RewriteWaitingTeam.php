<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\TeamToRegister;
use SpeedPuzzling\Web\Value\WholeTeamActor;

/**
 * The captain changes what they wrote down of a pair or team that still waits for its places (docs/features/
 * competitions-management/registration.md "One person registers the whole pair or team").
 */
readonly final class RewriteWaitingTeam implements SerializedByLock
{
    public function __construct(
        public WholeTeamActor $actor,
        public TeamToRegister $team,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->actor->competitionId);
    }
}
