<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The rows of an import that wait because the people they name do not fit "solo", "pair" or "team" - most often
 * a pair or team that names nobody.
 */
readonly final class ImportRowsWithoutPeople
{
    /**
     * @param list<string> $rowIds all of them
     * @param list<string> $unnamedPairRowIds those that say pair and name nobody
     * @param list<string> $unnamedTeamRowIds those that say team and name nobody
     */
    public function __construct(
        public array $rowIds,
        public array $unnamedPairRowIds,
        public array $unnamedTeamRowIds,
    ) {
    }

    public function unnamedCount(): int
    {
        return count($this->unnamedPairRowIds) + count($this->unnamedTeamRowIds);
    }
}
