<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * What a league calls one date of its season (docs/features/leagues/moving-divisions.md Part 4, `league.rules`
 * `seasonWord`): `week` (default, every text as always) or `round` - for a league that plays on irregular dates. A closed
 * choice: every text that says week has a `round` twin in every locale, picked by LeagueWords - never a typed word.
 */
enum LeagueSeasonWord: string
{
    case Week = 'week';
    case Round = 'round';
}
