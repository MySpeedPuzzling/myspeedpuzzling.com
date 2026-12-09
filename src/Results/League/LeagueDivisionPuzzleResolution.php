<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * LeagueDivisionPuzzles' answer: the season's puzzles in order (by the first night they appear in, then the round's
 * order), a decision for every division and puzzle, and the puzzles not assigned yet.
 */
readonly final class LeagueDivisionPuzzleResolution
{
    /**
     * @param list<string> $order puzzle ids
     * @param array<string, array<string, LeagueDivisionPuzzleDecision>> $decisions division id ('' = none) => puzzle id => decision
     * @param list<string> $notAssigned puzzle ids, in order
     */
    public function __construct(
        public array $order,
        public array $decisions,
        public array $notAssigned,
    ) {
    }

    /**
     * The puzzles a division shows, in order.
     *
     * @return list<string>
     */
    public function shownIn(string $divisionId): array
    {
        return array_values(array_filter(
            $this->order,
            fn (string $puzzleId): bool => ($this->decisions[$divisionId][$puzzleId] ?? null)?->shown() === true,
        ));
    }
}
