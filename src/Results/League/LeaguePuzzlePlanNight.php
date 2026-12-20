<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\RoundDay;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * A regular night of the league on the puzzle plan. Rounds of one event that start together at one place are one evening
 * with one pile of boxes: they share `tablesKey`, and the copies are counted per it.
 */
final readonly class LeaguePuzzlePlanNight
{
    /**
     * @param list<string> $puzzleIds the round's puzzles in its order
     */
    public function __construct(
        public string $roundId,
        public string $weekId,
        public string $competitionId,
        public string $competitionName,
        public string $roundName,
        public null|string $place,
        public null|string $sideId,
        public DateTimeImmutable $startsAt,
        public string $timezone,
        public bool $timeKnown,
        // false = played on one of the 7 days from $startsAt, which one is not known yet (RoundDay): "Week of …"
        public bool $dayKnown,
        public bool $started,
        public bool $recorded,
        public bool $mayEdit,
        public string $tablesKey,
        public array $puzzleIds,
        public string $puzzleFormat,
        public null|int $puzzlesToSolve,
    ) {
    }

    /**
     * The start as the night's own clock shows it.
     */
    public function localStart(): DateTimeImmutable
    {
        return RoundTimezone::toLocal($this->startsAt, $this->timezone);
    }

    /**
     * The start clock-driven things read (RoundDay)
     */
    public function latestStartsAt(): DateTimeImmutable
    {
        return RoundDay::latestStart($this->startsAt, $this->dayKnown);
    }

    /**
     * Each team solves one of the night's puzzles - what a plan is for.
     */
    public function isPickOne(): bool
    {
        return $this->puzzleFormat === RoundPuzzleFormat::Pick->value && $this->puzzlesToSolve === 1;
    }
}
