<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\WholeTeamActor;

/**
 * Anybody of a pair or team that one person registered gives it a name (docs/features/
 * competitions-management/registration.md "One person registers the whole pair or team").
 */
readonly final class NameWholeTeam implements SerializedByLock
{
    public function __construct(
        public WholeTeamActor $actor,
        public null|string $name,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->actor->competitionId);
    }
}
