<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\RoundPuzzlesNow;
use SpeedPuzzling\Web\Results\RoundToWorkOn;
use SpeedPuzzling\Web\Value\EventTime;
use SpeedPuzzling\Web\Value\League\LeagueNightState;
use SpeedPuzzling\Web\Value\RoundDay;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * A night (round) of a league as its manage pages show it. The counts and the state are told only for a night the viewer
 * may enter results of (`mayEnterResults` - they edit its event or manage the league, LeagueRoundRights) - null for a night
 * of somebody else's event. Its day, start time and event need `mayEdit`.
 */
readonly final class LeagueNight implements RoundToWorkOn
{
    public function __construct(
        public string $roundId,
        public string $competitionId,
        // "An event that is not public" when the viewer may not know which
        public string $competitionName,
        // As the organiser named it, '' when the viewer may not know the event
        public string $roundName,
        // Where in the league it is played, '' when the week says none
        public string $place,
        // What its name says beyond the week, day, division, place and event shown beside it - '' when nothing
        public string $ownName,
        public DateTimeImmutable $startsAt,
        // The local day it is played on (midnight UTC)
        public DateTimeImmutable $day,
        // Null when only the day is known
        public null|EventTime $time,
        // It is that day now, there (never for a night whose day is not known yet)
        public bool $today,
        // On a later day (a night whose day is not known yet: its week is not over)
        public bool $toCome,
        // The viewer edits its event (COMPETITION_EDIT)
        public bool $mayEdit,
        // Enters and publishes its results - everybody with $mayEdit, and the league's managers
        public bool $mayEnterResults,
        public null|LeagueNightState $state,
        // Teams (solo: people) entered in the night, and how many of them have a result
        public null|int $entries,
        public null|int $withResult,
        // As everybody may see them now - one still secret is only counted
        public RoundPuzzlesNow $puzzles,
        // The zone its start is typed and shown in (the round's own, else its event's country's)
        public string $timezone,
        // false = played on one of the 7 days from $day, which one is not known yet - $day is its week's first day (RoundDay)
        public bool $dayKnown = true,
        // The event's days ("Y-m-d", null when it has none): a night moved outside them is said before saving
        public null|string $eventFrom = null,
        public null|string $eventTo = null,
        // Who its entries are: people, pairs or teams
        public RoundCategory $category = RoundCategory::Solo,
        // Its results were public once: who was told then is not told again
        public bool $publishedBefore = false,
        // Everybody can open its event - else its results stay hidden once published
        public bool $eventPublic = true,
        // Its event (or its series) is a draft: only its organisers see it, whoever approves events has nothing to do
        public bool $eventDraft = false,
        // Timed online and its hosts have not decided every result: a league's manager cannot publish it yet (OnlineRoundDecided)
        public bool $waitsForHosts = false,
        // Entries with a result and no puzzle chosen, at a night where each picks its own
        public int $withoutPuzzle = 0,
        // The event's public standings that score a missing result as a no-show, '' when none does
        public string $noShowStandings = '',
        // A night of the last week: the awards night still ahead (RoundAwardsNight) - publishing it would give the final table away
        public null|DateTimeImmutable $awardsNight = null,
    ) {
    }

    /**
     * Its results wait for the awards night: from its day on, while nobody sees them yet
     */
    public function waitsForAwardsNight(): bool
    {
        return $this->awardsNight !== null
            && ($this->today || $this->toCome === false)
            && in_array($this->state, [LeagueNightState::Published, LeagueNightState::Incomplete], true) === false;
    }

    /**
     * The last moment it may start - its start, or for a night whose day is not known yet its week's last day (RoundDay)
     */
    public function latestStartsAt(): DateTimeImmutable
    {
        return RoundDay::latestStart($this->startsAt, $this->dayKnown);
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
