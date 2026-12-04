<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeagueDivisionInput;
use SpeedPuzzling\Web\Results\League\LeagueEntrantInput;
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
 * never reads a key; a new strategy needs no change here). Pure and static. Hidden teams
 * (`LeagueEntrantInput::$hiddenFromViewer`) are ranked like the others; topBySide() and the award lines skip them before
 * cutting; the reader drops their rows after ranking.
 *
 * CONTRACT STUB (package F): one empty table per division (in the scoring mode's format, weeks counted per division),
 * so the pages can render, and the rules warnings (`unknown_rule`, `rule_param_dropped`, `rules_newer_version`).
 * Package CORE replaces the body of compute() and keeps the signatures.
 */
final readonly class LeagueCalculator
{
    public const int TOP_PER_SIDE = 3;

    public static function compute(LeagueResolvedRules $rules, LeagueInput $input): LeagueResult
    {
        $weeksCounting = count(array_filter($input->weeks, static fn (LeagueWeekInput $week): bool => $week->countsAtAll));
        $divisionIds = $input->divisions === []
            ? [null]
            : array_map(static fn (LeagueDivisionInput $division): string => $division->id, $input->divisions);
        $format = $rules->scoring->rule->valueFormat($rules->scoring->params);
        $tables = [];

        foreach ($divisionIds as $divisionId) {
            $weeksCounted = count(array_filter($input->weeks, static fn (LeagueWeekInput $week): bool => $input->isCounted($week, $divisionId)));
            $tables[] = new LeagueTable($divisionId, $weeksCounted < $weeksCounting, $weeksCounted, $weeksCounting, [], $format);
        }

        $warnings = array_map(static fn (string $family): LeagueWarning => new LeagueWarning(LeagueWarningKind::UnknownRule, family: $family), $rules->unknownFamilies);

        foreach ($rules->droppedParams as $dropped) {
            [$family, $param] = explode('.', $dropped, 2) + [1 => ''];
            $warnings[] = new LeagueWarning(LeagueWarningKind::RuleParamDropped, family: $family, param: $param);
        }

        if ($rules->newerVersion) {
            $warnings[] = new LeagueWarning(LeagueWarningKind::RulesNewerVersion);
        }

        return new LeagueResult(tables: $tables, groupTables: [], awards: [], warnings: $warnings);
    }

    /**
     * Each side's best teams in table order - ranked rows only, hidden teams skipped so the next moves up (plan
     * §3.2.9), at most TOP_PER_SIDE.
     *
     * @param array<string, string> $sideOfTeam team id => side id
     * @param array<string, LeagueEntrantInput> $entrants by id (`hiddenFromViewer`)
     *
     * @return array<string, list<string>> side id => team ids
     */
    public static function topBySide(LeagueTable $table, array $sideOfTeam, array $entrants): array
    {
        $top = [];

        foreach ($table->rows as $row) {
            $sideId = $sideOfTeam[$row->entrantId] ?? null;

            if ($sideId === null || $row->rank === null || ($entrants[$row->entrantId] ?? null)?->hiddenFromViewer === true) {
                continue;
            }

            if (count($top[$sideId] ?? []) < self::TOP_PER_SIDE) {
                $top[$sideId][] = $row->entrantId;
            }
        }

        return $top;
    }
}
