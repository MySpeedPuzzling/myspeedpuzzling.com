<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\RoundPuzzlesNow;
use SpeedPuzzling\Web\Value\EventTime;
use SpeedPuzzling\Web\Value\League\LeagueNightState;

/**
 * A night (round) of a league as its manage pages show it. The counts and the state are told only for a night the viewer
 * may enter results of (`mayEdit`) - null for a night of somebody else's event.
 */
readonly final class LeagueNight
{
    public function __construct(
        public string $roundId,
        public string $competitionId,
        public string $competitionName,
        // As the organiser named it
        public string $roundName,
        // What its name says beyond the week, day, division, place and event shown beside it - '' when nothing
        public string $ownName,
        // The local day it is played on (midnight UTC)
        public DateTimeImmutable $day,
        // Null when only the day is known
        public null|EventTime $time,
        public bool $mayEdit,
        public null|LeagueNightState $state,
        // Teams (solo: people) entered in the night, and how many of them have a result
        public null|int $entries,
        public null|int $withResult,
        // As everybody may see them now - one still secret is only counted
        public RoundPuzzlesNow $puzzles,
    ) {
    }

    public function puzzlesCount(): int
    {
        return count($this->puzzles->slots);
    }

    public function secretPuzzlesCount(): int
    {
        return count($this->puzzles->slots) - count($this->puzzles->puzzles);
    }
}
