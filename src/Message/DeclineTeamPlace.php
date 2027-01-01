<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * "I'm not playing": the name goes off the list and the place in the captain's team is free (docs/features/
 * competitions-management/registration.md "One person registers the whole pair or team").
 * Without an account by the link alone; never anybody who took their place.
 */
readonly final class DeclineTeamPlace implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $token,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
