<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * What a league is (docs/features/leagues/ranking.md): a season of weeks with teams, or an organisation's ranking of
 * people over time. One object with one home, name, address, rights and lock; the kind never changes. What each kind
 * refuses of the other is LeagueKindGuard's.
 */
enum LeagueKind: string
{
    case Season = 'season';
    case Rolling = 'rolling';
}
