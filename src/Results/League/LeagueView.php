<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * A league as its pages, JSON and API render it (LeagueReader): the league, its structure and its computed tables. The
 * public view has no warnings and no unlinked entries, and its hidden rows are dropped after ranking; the entrants'
 * ids are keys for the templates only, never printed.
 */
readonly final class LeagueView
{
    /**
     * @param list<LeagueWeekInput> $weeks
     * @param list<LeagueDivisionInput> $divisions
     * @param list<LeagueGroupInput> $groups
     * @param array<string, LeagueEntrantInput> $entrants by id
     */
    public function __construct(
        public string $leagueId,
        public string $name,
        public string $slug,
        public RoundCategory $category,
        public null|string $description,
        public LeagueRules $rules,
        public null|string $seriesId,
        public null|string $organizationId,
        public bool $published,
        public array $weeks,
        public array $divisions,
        public array $groups,
        public array $entrants,
        public LeagueResult $result,
    ) {
    }
}
