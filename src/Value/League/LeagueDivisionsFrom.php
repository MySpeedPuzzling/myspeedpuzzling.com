<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * Where a result's league division comes from (docs/features/leagues/moving-divisions.md Part 1, `league.rules`
 * `divisionsFrom`): `team` (default) = the team's own division, as always; `event` = the division the entry had at the
 * event (`competition_participant_round.division_id` / `competition_team.division_id`), through the league's own
 * mapping `league_division_event_division` - players move between divisions during the season.
 */
enum LeagueDivisionsFrom: string
{
    case Team = 'team';
    case Event = 'event';
}
