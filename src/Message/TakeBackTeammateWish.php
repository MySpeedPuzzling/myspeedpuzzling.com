<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * Whoever asked for a person takes it back while the organisers have not decided. Anybody else's, or one that is over: nothing happens.
 */
readonly final class TakeBackTeammateWish implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        // With an account, or by the personal link of a registration without one: exactly one of them
        public null|string $playerId,
        public null|string $guestRegistrationId,
        public string $wishId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
