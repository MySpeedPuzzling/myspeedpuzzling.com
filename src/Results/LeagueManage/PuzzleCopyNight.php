<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\PuzzleCopyEffect;
use SpeedPuzzling\Web\Value\RoundPuzzleSet;

/**
 * Another night of the league that may take a night's puzzles (PuzzleCopyNights)
 */
readonly final class PuzzleCopyNight
{
    /**
     * @param list<string> $leagueIds every league it is a night of together with the night copied from
     * @param list<string> $leagueNames
     * @param list<string> $lines "Week 6", "Competitive", what its name says beyond that
     */
    public function __construct(
        public string $roundId,
        public string $competitionId,
        // Where it is played: the league's place, else its event
        public string $place,
        public DateTimeImmutable $startsAt,
        public string $timezone,
        // false = on one of the 7 days from its start, which one is not known yet (RoundDay)
        public bool $dayKnown,
        public array $lines,
        // In the same week (round of the season) as the night copied from, in every league both are in
        public bool $sameWeek,
        public array $leagueIds,
        public array $leagueNames,
        public RoundPuzzleSet $puzzles,
        public PuzzleCopyEffect $effect,
    ) {
    }

    /**
     * Ticked when the page opens: only a night that loses nothing, and only of the same week
     */
    public function tickedAtFirst(): bool
    {
        return $this->sameWeek && $this->effect === PuzzleCopyEffect::Fills;
    }
}
