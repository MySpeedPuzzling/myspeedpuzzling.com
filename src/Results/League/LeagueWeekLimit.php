<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * What a missed week scores under `time_limit` for one (week, division): the round's limit × 60 + the penalty × its pieces. null minutes = no limit = no value. `penaltySecondsPerPiece` = the
 * league's (LeagueRules::$penaltySecondsPerPiece), set by the reader - the missed-week rule sees no other rules.
 */
readonly final class LeagueWeekLimit
{
    public function __construct(
        public null|int $minutesLimit,
        public null|int $piecesCount,
        public int $penaltySecondsPerPiece = 0,
    ) {
    }
}
