<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunLock;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;

/**
 * A host drops a recording without a Done: it does not count and its person solves the round live
 * (docs/features/online-competitions/venue-parts.md §7 "Comes on the day as well")
 */
readonly final class DropAdvanceRun implements SerializedByLocks
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public string $runId,
        public string $actingPlayerId,
        // What the host's page showed: a run that has moved on since is looked at again
        public OnlineAdvanceRunStatus $seenStatus,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }

    public function moreLockKeys(): array
    {
        return [OnlineAdvanceRunLock::key($this->runId)];
    }
}
