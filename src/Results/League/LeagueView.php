<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\League\LeagueIdentity;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * A league as its pages, JSON and API render it (LeagueReader): the league, its home, weeks with their rounds,
 * divisions, sides, teams with their people and the computed tables. The organiser-only parts (`unlinked`,
 * `removedTeams`, `tickets`, `identity`) are empty in the public view, which also leaves out removed teams, warnings and the cells'
 * puzzles, and drops hidden rows after ranking. Ids are keys for the templates only, never printed.
 */
readonly final class LeagueView
{
    /**
     * @param list<LeagueViewWeek> $weeks
     * @param list<LeagueDivisionInput> $divisions
     * @param list<LeagueGroupInput> $groups
     * @param array<string, LeagueViewTeam> $teams by id
     * @param list<LeagueUnlinkedEntry> $unlinked organiser only
     * @param list<string> $removedTeams organiser only - team ids
     * @param array<string, list<string>> $tickets organiser only - team id => its tickets
     * @param null|LeagueIdentity $identity organiser only - "who is which team", for the teams page (derived links)
     * @param list<LeaguePart> $parts what the league is shown in, one at a time (side-tables.md) - empty = one whole
     * @param null|LeaguePart $part the one this view is of - null = the whole league
     * @param null|LeagueWeekRanking $weekRanking one date of the table of everybody, when asked for
     * @param LeagueSeasonPuzzles $puzzles "Puzzles this season" per division (league-division-puzzles)
     */
    public function __construct(
        public string $leagueId,
        public string $name,
        public string $slug,
        public RoundCategory $category,
        public null|string $description,
        public LeagueRules $rules,
        public bool $published,
        public LeagueHome $home,
        public array $weeks,
        public array $divisions,
        public array $groups,
        public array $teams,
        public LeagueResult $result,
        public array $unlinked = [],
        public array $removedTeams = [],
        public array $tickets = [],
        public null|LeagueIdentity $identity = null,
        public LeagueSeasonPuzzles $puzzles = new LeagueSeasonPuzzles(),
        public array $parts = [],
        public null|LeaguePart $part = null,
        public null|LeagueWeekRanking $weekRanking = null,
    ) {
    }
}
