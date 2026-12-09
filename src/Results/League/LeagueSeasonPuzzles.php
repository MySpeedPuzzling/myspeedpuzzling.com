<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * "Puzzles this season" of a LeagueView (LeagueReader + LeagueDivisionPuzzles): the season's puzzles the view may show
 * (in order), what each division shows, the organiser's decisions per division and puzzle and the puzzles not assigned
 * yet, and the league's top-times setting. Keys of `divisions` / `decisions` are division ids, '' for a league without
 * divisions. The public view leaves hidden puzzles out and carries no decisions; top times only there.
 */
readonly final class LeagueSeasonPuzzles
{
    /**
     * @param array<string, LeagueSeasonPuzzle> $puzzles by puzzle id, in the season's order
     * @param array<string, list<LeagueDivisionPuzzle>> $divisions
     * @param array<string, array<string, LeagueDivisionPuzzleDecision>> $decisions organiser only
     * @param list<string> $notAssigned organiser only - puzzle ids
     */
    public function __construct(
        public bool $showTopTimes = true,
        public array $puzzles = [],
        public array $divisions = [],
        public array $decisions = [],
        public array $notAssigned = [],
    ) {
    }

    /**
     * @return list<LeagueDivisionPuzzle>
     */
    public function of(null|string $divisionId): array
    {
        return $this->divisions[$divisionId ?? ''] ?? [];
    }
}
