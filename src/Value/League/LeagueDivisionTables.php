<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * Which rows and cells a division table shows when divisions come from the event (moving-divisions.md Part 1 "Division
 * tables", `league.rules` `divisionTables`; read only with LeagueDivisionsFrom::Event):
 * - `played_here` (default): every team with a result in the division, and the teams in it now - the points earned in it;
 *   a date played in another division shows that division's mark;
 * - `now_all`: the teams in the division now - every result, from any division, each with its division's mark;
 * - `now_here`: the teams in the division now - the points earned in it, other dates as in `played_here`.
 */
enum LeagueDivisionTables: string
{
    case PlayedHere = 'played_here';
    case NowAll = 'now_all';
    case NowHere = 'now_here';

    /**
     * Whether a table's rows are the teams in the division now (else everybody who played in it, and those now in it).
     */
    public function rowsAreTeamsNow(): bool
    {
        return $this !== self::PlayedHere;
    }

    /**
     * Whether a team's cells carry every result, from any division (else only those earned in the division).
     */
    public function showsEveryDivision(): bool
    {
        return $this === self::NowAll;
    }
}
