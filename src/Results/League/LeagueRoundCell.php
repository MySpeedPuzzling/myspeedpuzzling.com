<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Results\StandingRoundScore;

/**
 * One entry of a league team in one round of a week (the reader resolved the entry to the team - docs/features/leagues/README.md "Who is which team"): its round score as the event standings compute it (StandingCalculator::scoreOf), the make-up, substitute and one-missing marks (`withSubstitute` = a league link/override or the result's own "With a substitute"), the round's pieces and - only with `showVsExpected` - the puzzle's expected seconds. `puzzleId` = the puzzle the entry solved (the round's one puzzle, or the one chosen in a pick round; null when unknown - J15); `entryRef` = the entry (`participant_round:<id>` / `team:<id>`).
 */
readonly final class LeagueRoundCell
{
    public function __construct(
        public string $weekId,
        public string $roundId,
        public null|string $divisionId,
        public string $entrantId,
        public StandingRoundScore $score,
        public bool $makeUp = false,
        public bool $withSubstitute = false,
        public null|int $piecesCount = null,
        public null|int $expectedSeconds = null,
        public null|string $puzzleId = null,
        public null|string $entryRef = null,
        // The pair/team played with somebody missing (the result's own mark, official-results.md "Who played") - it counts
        public bool $oneMissing = false,
    ) {
    }
}
