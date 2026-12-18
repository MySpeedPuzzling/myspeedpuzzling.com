<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

use SpeedPuzzling\Web\Value\League\Ranking\RankingWho;

/**
 * Whose the lines of a ranking are (RankingSettlement). Somebody new has an id of this answer only (`new-…`).
 */
readonly final class RankingSettled
{
    /**
     * @param array<array-key, RankingWho> $who the lines that were asked about => the answer
     * @param array<array-key, string> $personIds line key => person id, of every line that is somebody's
     * @param array<string, array-key> $newPeople person id => the line that made them
     * @param array<string, string> $accounts person id => the account that came with a line of theirs
     * @param array<array-key, string> $maybe line key => another person of the ranking the same human may be
     * @param array<string, string> $isNow person without a line any more => who they turned out to be, by their account
     * @param list<string> $newlyShared name keys
     */
    public function __construct(
        public array $who,
        public array $personIds,
        public array $newPeople,
        public array $accounts,
        public array $maybe,
        public array $isNow,
        public array $newlyShared,
    ) {
    }
}
