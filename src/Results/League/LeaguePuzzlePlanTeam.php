<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

final readonly class LeaguePuzzlePlanTeam
{
    /**
     * @param array<string, LeaguePuzzlePlanCell> $cells by week id - a week missing here has no night for the team
     * @param list<string> $unknownWeekIds weeks with several nights where it is not known which one is the team's
     * @param list<string> $alsoHad puzzles it solved outside its cells (a make-up no cell took, a second night)
     * @param list<string> $secondRoundIds nights to come it is entered in besides the one of its cell - one puzzle a week, so they hold none
     */
    public function __construct(
        public string $id,
        public string $name,
        public null|string $divisionId,
        // Which evening it plays: its side, else its place
        public string $evening,
        public array $cells,
        public array $unknownWeekIds = [],
        public array $alsoHad = [],
        public array $secondRoundIds = [],
    ) {
    }
}
