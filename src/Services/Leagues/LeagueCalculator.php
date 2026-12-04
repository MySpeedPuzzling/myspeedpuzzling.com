<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeagueAwards;
use SpeedPuzzling\Web\Results\League\LeagueDivisionInput;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueResult;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Results\League\LeagueWeekInput;
use SpeedPuzzling\Web\Value\League\LeagueRules;

/**
 * The league table (docs/features/leagues/README.md "Scoring"): week cells, the field, missed weeks, the mode's week
 * values, best N, ties, side tables and awards. Pure and static.
 *
 * CONTRACT STUB (package F): one empty table per division, so the pages can render. Package CORE replaces the body.
 */
final readonly class LeagueCalculator
{
    public static function compute(LeagueRules $rules, LeagueInput $input): LeagueResult
    {
        $weeksCounting = count(array_filter($input->weeks, static fn (LeagueWeekInput $week): bool => $week->countsAtAll));
        $weeksCounted = count(array_filter($input->weeks, static fn (LeagueWeekInput $week): bool => $week->countsAtAll && $week->counted));
        $divisionIds = $input->divisions === []
            ? [null]
            : array_map(static fn (LeagueDivisionInput $division): string => $division->id, $input->divisions);

        return new LeagueResult(
            tables: array_map(
                static fn (null|string $divisionId): LeagueTable => new LeagueTable($divisionId, $weeksCounted < $weeksCounting, $weeksCounted, $weeksCounting, []),
                $divisionIds,
            ),
            groupTables: [],
            awards: new LeagueAwards(),
        );
    }
}
