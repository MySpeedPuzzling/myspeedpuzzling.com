<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\WholeTeamActor;

/**
 * Somebody else who took their place looks after the pair or team from now on; the captain stays in it (docs/features/
 * competitions-management/registration.md "One person registers the whole pair or team").
 */
readonly final class HandWholeTeamOver implements SerializedByLock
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
