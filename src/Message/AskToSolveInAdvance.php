<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * A name typed at a round's private address for solving in advance, or a signed-in player's tap there
 * (docs/features/online-competitions/venue-parts.md §7). The answer never says whether the name is known: a host decides.
 * Only a signed-in player whose own place in the round is proven goes on at once. `$waitToken` is the form's own secret -
 * the same form sent twice is one request.
 */
readonly final class AskToSolveInAdvance implements SerializedByLock
{
    public function __construct(
        public string $requestId,
        public string $competitionId,
        public string $roundId,
        public null|string $typedName,
        public null|string $playerId,
        public string $waitToken,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
