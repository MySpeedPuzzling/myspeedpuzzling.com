<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\WholeTeamActor;

/**
 * The captain writes somebody down for a free place of their pair or team (docs/features/
 * competitions-management/registration.md "One person registers the whole pair or team").
 */
readonly final class AddTeamPlaceName implements SerializedByLock
{
    public function __construct(
        public WholeTeamActor $actor,
        public string $name,
        // Picked from the suggestions
        public null|string $pickedPlayerId = null,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->actor->competitionId);
    }
}
