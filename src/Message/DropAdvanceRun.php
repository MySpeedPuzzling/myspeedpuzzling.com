<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * A host drops a recording without a Done: it does not count and its person solves the round live
 * (docs/features/online-competitions/venue-parts.md §7 "Comes on the day as well")
 */
readonly final class DropAdvanceRun implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public string $runId,
        public string $actingPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
