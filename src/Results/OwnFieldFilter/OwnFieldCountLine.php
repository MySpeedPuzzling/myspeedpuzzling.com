<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\OwnFieldFilter;

/**
 * The counts per value of one own field over the rows the other filters leave (docs/features/own-field-filters.md F2):
 * "Bought 12 · Traded 4 · not filled 30". Every chip is a filter to tap; a value no row has is left out unless it is
 * chosen.
 */
readonly final class OwnFieldCountLine
{
    /**
     * @param list<array{token: string, label: string, count: int, active: bool}> $chips
     */
    public function __construct(
        public OwnFilterField $field,
        public array $chips,
    ) {
    }

    public function isFiltered(): bool
    {
        foreach ($this->chips as $chip) {
            if ($chip['active']) {
                return true;
            }
        }

        return false;
    }
}
