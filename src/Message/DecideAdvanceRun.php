<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunLock;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;

/**
 * A host accepts or refuses a solve recorded in advance (docs/features/online-competitions/venue-parts.md §7, step 6).
 * Accepting without a time or pieces takes what was sent; with one it is the host's corrected result. What the page warned
 * of (a late Done, a wrong clock, missing pictures …) is accepted only with its name in `$looks`: what
 * the host's page showed and they confirmed having looked at. `$seenStatus` = what the host's page
 * showed: another host's decision meanwhile is never overwritten unseen. Nothing is official before the round is over
 * (ReleaseAdvanceRuns).
 */
readonly final class DecideAdvanceRun implements SerializedByLocks
{
    /**
     * @param list<string> $looks
     */
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public string $runId,
        public string $actingPlayerId,
        public bool $accept,
        public OnlineAdvanceRunStatus $seenStatus,
        public array $looks = [],
        public null|int $seconds = null,
        public null|int $piecesPlaced = null,
        public null|string $reason = null,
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
