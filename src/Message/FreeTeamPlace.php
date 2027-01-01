<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\WholeTeamActor;

/**
 * The captain takes somebody off their pair or team who has not taken their place yet: the place is free, the link is dead
 * (docs/features/competitions-management/registration.md "One person registers the whole pair or team").
 */
readonly final class FreeTeamPlace implements SerializedByLock
{
    public function __construct(
        public WholeTeamActor $actor,
        public string $participantId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->actor->competitionId);
    }
}
