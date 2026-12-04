<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeagueDivisionInput;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRules;
use SpeedPuzzling\Web\Results\League\LeagueResult;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Results\League\LeagueWarning;
use SpeedPuzzling\Web\Results\League\LeagueWeekInput;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;

/**
 * The league table (docs/features/leagues/README.md "Scoring"): week cells, the field, missed weeks, the week values,
 * the kept weeks, ties, side tables and award lines - every rule through the resolved strategies (J20: the calculator
 * never reads a key; a new strategy needs no change here). Pure and static.
 *
 * CONTRACT STUB (package F): one empty table per division, so the pages can render, and an `unknown_rule` warning per
 * family read as its default. Package CORE replaces the body and keeps the signature.
 */
final readonly class LeagueCalculator
{
    public static function compute(LeagueResolvedRules $rules, LeagueInput $input): LeagueResult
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
            awards: [],
            warnings: array_map(static fn (string $family): LeagueWarning => new LeagueWarning(LeagueWarningKind::UnknownRule, family: $family), $rules->unknownFamilies),
        );
    }
}
