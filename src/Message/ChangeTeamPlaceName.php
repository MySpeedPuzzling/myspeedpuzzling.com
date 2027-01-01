<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\WholeTeamActor;

/**
 * The captain corrects the name of somebody who has not taken their place yet (docs/features/
 * competitions-management/registration.md "One person registers the whole pair or team").
 */
readonly final class ChangeTeamPlaceName implements SerializedByLock
{
    public function __construct(
        public WholeTeamActor $actor,
        public string $participantId,
        public string $name,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->actor->competitionId);
    }
}
