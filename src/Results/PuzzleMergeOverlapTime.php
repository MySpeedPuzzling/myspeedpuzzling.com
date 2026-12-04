<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One result of a person who has results on more than one puzzle of a merge request (GetPuzzleMergeOverlap).
 */
readonly final class PuzzleMergeOverlapTime
{
    public function __construct(
        public string $timeId,
        public string $puzzleId,
        // null for a result without a time
        public null|int $secondsToSolve,
        // An unfinished result (pieces placed) is not a solve
        public bool $finished,
        // The solve day as "2026-11-30", or the month / year a result knows no more of ("2026-11", "2026")
        public string $solvedDay,
        public bool $firstAttempt,
        // 1 = solo, 2 = pair, more = team (registered members and guests)
        public int $groupSize,
        public bool $suspicious,
    ) {
    }
}
