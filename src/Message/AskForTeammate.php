<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * Somebody in a pair or team asks for another person on a free place of it. The organisers decide (registration.md "Own questions").
 */
readonly final class AskForTeammate implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        // With an account, or by the personal link of a registration without one: exactly one of them
        public null|string $playerId,
        public null|string $guestRegistrationId,
        public string $roundId,
        // As it was written; the account of whom they picked from the suggestions
        public string $name,
        public null|string $pickedPlayerId = null,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
