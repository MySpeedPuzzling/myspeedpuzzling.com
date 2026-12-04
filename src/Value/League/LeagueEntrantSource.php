<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * Where a league team came from.
 */
enum LeagueEntrantSource: string
{
    case Manual = 'manual';
    case Import = 'import';
    case Api = 'api';
}
