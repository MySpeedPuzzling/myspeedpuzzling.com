<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;

/**
 * A list of points brought again, against its lines already in the ranking (RankingListComparison).
 */
readonly final class RankingListDiff
{
    /**
     * @param array<int, RankingImportedLine> $lines every row of the list, told apart from the others of its name and event
     * @param array<int, LeagueRankingPoint> $points row => the line it is already; the other rows are new
     * @param list<LeagueRankingPoint> $gone not in the list any more
     * @param array<string, true> $renamed line ids
     * @param array<string, string> $moved line id => the event it was of (`importedEventKey()`): of another event or day now
     * @param array<int, LeagueRankingPoint> $nameless row => the line whose name was deleted for good (hidden-names.md): it
     *        stays exactly as it is, and the row is in none of the others
     */
    public function __construct(
        public array $lines,
        public array $points,
        public array $gone,
        public array $renamed,
        public array $moved,
        public array $nameless = [],
    ) {
    }
}
