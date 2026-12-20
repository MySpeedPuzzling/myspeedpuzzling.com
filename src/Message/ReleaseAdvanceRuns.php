<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * The accepted solves recorded in advance of a round become official results (docs/features/online-competitions/
 * venue-parts.md §7): queued for a little after the round's end (OnlineRoundEndSafetyNet) and by an accept after it; by a
 * host's hand for a round that never ran. `$endsAtMs` = the end it was queued for - a Reset and another run of the round
 * leave it behind.
 */
readonly final class ReleaseAdvanceRuns implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public null|int $endsAtMs = null,
        public bool $byHand = false,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
