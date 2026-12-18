<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeagueAwardLine;
use SpeedPuzzling\Web\Results\League\LeagueDivisionInput;
use SpeedPuzzling\Web\Results\League\LeagueEntrantInput;
use SpeedPuzzling\Web\Results\League\LeagueGroupInput;
use SpeedPuzzling\Web\Results\League\LeagueGroupTable;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRules;
use SpeedPuzzling\Web\Results\League\LeagueResult;
use SpeedPuzzling\Web\Results\League\LeagueRoundCell;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Results\League\LeagueTieBreakContext;
use SpeedPuzzling\Web\Results\League\LeagueTotalContext;
use SpeedPuzzling\Web\Results\League\LeagueWarning;
use SpeedPuzzling\Web\Results\League\LeagueWeekCell;
use SpeedPuzzling\Web\Results\League\LeagueWeekInput;
use SpeedPuzzling\Web\Results\StandingRoundScore;
use SpeedPuzzling\Web\Services\OfficialResultsRanking;
use SpeedPuzzling\Web\Value\CountBest;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;
use SpeedPuzzling\Web\Value\StandingOrder;
use SpeedPuzzling\Web\Value\StandingScoreStatus;

/**
 * The league table (docs/features/leagues/README.md "Scoring"): week cells, the field, missed weeks, the week values,
 * the kept weeks, ties, side tables and award lines - every rule through the resolved strategies (J20: the calculator
 * never reads a key; a new strategy needs no change here). Pure and static. Hidden teams
 * (`LeagueEntrantInput::$hiddenFromViewer`) are ranked like the others; topBySide() and the award lines skip them before
 * cutting; the reader drops their rows after ranking.
 *
 * Per division (null = a league without divisions), per week that counts now for it (LeagueInput::isCounted()):
 * 0. a night played with a substitute (`LeagueRoundCell::$withSubstitute`) is left out when the count policy says it does
 *    not count (substituteNightCounts(), README "Who played") - the week is a missed one, marked as played with a
 *    substitute;
 * 1. a team's **week cell** = its best round cell of the week (the cells' `weekId` is final - the reader placed make-ups,
 *    LeagueMakeUpWeek): finished first (under `finished_rounds_first`), then the round score, then the pieces placed, a
 *    regular round before a make-up. Picked from the raw result, before any field exists - a points value cannot pick
 *    the cell its own field is built from. Two or more = `played_twice`.
 * 2. the **field** (only when the mode compares in a field): every team's week cell on the same puzzle in the division,
 *    any counted week (J15), when every week cell of the week names its puzzle; else the week's cells, with an organiser
 *    warning `different_puzzles` when some name one and some do not.
 * 3. a counted week without a cell, for a team that has a cell in the division in some counted week: the missed-week
 *    rule's score, valued by the mode's missedWeekValue() (time modes value it like a played cell, points and percent
 *    modes give 0).
 * 4. the kept weeks: CountBest::select() over the valued weeks, `required` from the count policy; the selector runs the
 *    rules' `order` for modes valued on their own and `total_only` for modes compared in a field (points, percent - plan
 *    §3.2.7; comparesInField() is the one discriminator that is not a key). A missed-but-scored week never counts as
 *    finished. The total is the mode's.
 * 5. ranked = a total, at least one week played, the minimum weeks played, and - for modes that rank only complete
 *    teams (time modes) - the required weeks valued. Ranked rows by total, then the tie-break list in order; equal after
 *    all of them = the same place (1, 2, 2, 4). Unranked rows follow ("3 of 4"): most weeks first.
 */
final readonly class LeagueCalculator
{
    public const int TOP_PER_SIDE = 3;

    private const array SCORING_STATUSES = [StandingScoreStatus::Finished, StandingScoreStatus::Unfinished, StandingScoreStatus::UnfinishedWithoutLimit];

    public static function compute(LeagueResolvedRules $rules, LeagueInput $input): LeagueResult
    {
        $warnings = self::rulesWarnings($rules);
        $divisionIds = $input->divisions === []
            ? [null]
            : array_map(static fn (LeagueDivisionInput $division): string => $division->id, $input->divisions);
        $mode = $rules->scoring;
        $format = $mode->rule->valueFormat($mode->params);
        $lowerIsBetter = $mode->rule->lowerIsBetter($mode->params);
        $sideIds = array_map(static fn (LeagueGroupInput $group): string => $group->id, $input->groups);
        $tables = [];
        $groupTables = [];
        $awards = [];

        foreach ($divisionIds as $divisionId) {
            $table = self::table($rules, $input, $divisionId, $warnings);
            $tables[] = $table;

            $sideOfTeam = [];

            foreach ($input->entrants as $entrant) {
                if ($entrant->groupId !== null && self::sameId($entrant->divisionId, $divisionId)) {
                    $sideOfTeam[$entrant->id] = $entrant->groupId;
                }
            }

            if ($sideOfTeam !== []) {
                $sides = $rules->sides;
                $sideTable = $sides->rule->sides($table, $sideOfTeam, $sideIds, $lowerIsBetter, $sides->params);
                $groupTables[] = new LeagueGroupTable(
                    divisionId: $divisionId,
                    rows: $sideTable->rows,
                    k: $sideTable->k,
                    topBySide: self::topBySide($table, $sideOfTeam, $input->entrants),
                    format: $sides->rule->valueFormat($format, $sides->params),
                );
            }

            foreach ($rules->awards as $award) {
                $line = $award->rule->award($table, $input, $award->params);
                $awards[] = new LeagueAwardLine($line->key, $line->nameKey, $divisionId, $line->entries, $award->rule->valueFormat($award->params));
            }
        }

        return new LeagueResult(tables: $tables, groupTables: $groupTables, awards: $awards, warnings: self::unique($warnings));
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

    /**
     * The best of a team's round cells in one week (step 1) - also what the reader shows as the week's entry.
     *
     * @param non-empty-list<LeagueRoundCell> $cells
     */
    public static function bestCell(array $cells, StandingOrder $order): LeagueRoundCell
    {
        usort($cells, static function (LeagueRoundCell $a, LeagueRoundCell $b) use ($order): int {
            $aFinished = $a->score->status === StandingScoreStatus::Finished;
            $bFinished = $b->score->status === StandingScoreStatus::Finished;

            if ($order === StandingOrder::FinishedRoundsFirst && $aFinished !== $bFinished) {
                return $aFinished ? -1 : 1;
            }

            if (($a->score->scoreSeconds === null) !== ($b->score->scoreSeconds === null)) {
                return $a->score->scoreSeconds === null ? 1 : -1;
            }

            return ($a->score->scoreSeconds <=> $b->score->scoreSeconds)
                ?: self::compareResults($a->score, $b->score)
                ?: ($a->makeUp <=> $b->makeUp)
                ?: strcmp($a->roundId, $b->roundId)
                ?: strcmp((string) $a->entryRef, (string) $b->entryRef);
        });

        return $cells[0];
    }

    /**
     * @param list<LeagueWarning> $warnings
     */
    private static function table(LeagueResolvedRules $rules, LeagueInput $input, null|string $divisionId, array &$warnings): LeagueTable
    {
        $mode = $rules->scoring;
        $count = $rules->count;
        $missedWeek = $rules->missedWeek;
        $format = $mode->rule->valueFormat($mode->params);
        $lowerIsBetter = $mode->rule->lowerIsBetter($mode->params);
        $comparesInField = $mode->rule->comparesInField($mode->params);
        $ranksOnlyComplete = $mode->rule->ranksOnlyComplete($mode->params);
        $selectorOrder = $comparesInField ? StandingOrder::TotalOnly : $rules->roundRules->order;

        /** @var array<string, LeagueEntrantInput> $entrants */
        $entrants = array_filter($input->entrants, static fn (LeagueEntrantInput $entrant): bool => self::sameId($entrant->divisionId, $divisionId));
        // M per division (S2): a counting week holding regular rounds of other divisions only is not part of this one's season
        $seasonWeekIds = array_values(array_map(
            static fn (LeagueWeekInput $week): string => $week->id,
            array_filter($input->weeks, static fn (LeagueWeekInput $week): bool => $week->countsAtAll && !($input->outsideSeasonByWeekDivision[LeagueInput::weekDivisionKey($week->id, $divisionId)] ?? false)),
        ));
        $weeksCounting = count($seasonWeekIds);
        /** @var array<string, LeagueWeekInput> $countedWeeks */
        $countedWeeks = [];

        foreach ($input->weeks as $week) {
            if ($input->isCounted($week, $divisionId)) {
                $countedWeeks[$week->id] = $week;
            }
        }

        $weeksCounted = count($countedWeeks);

        // Step 1: the round cells of the division's teams, by team and week; the best one per counted week
        /** @var array<string, array<string, non-empty-list<LeagueRoundCell>>> $cellsOf */
        $cellsOf = [];
        // Step 0: nights played with a substitute that do not count - team id => week id => true (a missed week then)
        $substituteCounts = $count->rule->substituteNightCounts($count->params);
        /** @var array<string, array<string, true>> $substituteOnly */
        $substituteOnly = [];

        foreach ($input->cells as $cell) {
            if (!isset($entrants[$cell->entrantId]) || !self::sameId($cell->divisionId, $divisionId) || !in_array($cell->score->status, self::SCORING_STATUSES, true)) {
                continue;
            }

            if ($cell->withSubstitute && $substituteCounts === false) {
                $substituteOnly[$cell->entrantId][$cell->weekId] = true;

                continue;
            }

            $cellsOf[$cell->entrantId][$cell->weekId][] = $cell;
        }

        /** @var array<string, array<string, LeagueRoundCell>> $weekBest week id => team id => its week cell */
        $weekBest = [];
        /** @var array<string, true> $appears */
        $appears = [];

        // In the teams' and weeks' order, whatever the order of the cells - the warnings and fields come out the same
        foreach (array_keys($entrants) as $entrantId) {
            foreach (array_keys($countedWeeks) as $weekId) {
                $cells = $cellsOf[$entrantId][$weekId] ?? null;

                if ($cells === null) {
                    continue;
                }

                $weekBest[$weekId][(string) $entrantId] = self::bestCell($cells, $rules->roundRules->order);
                $appears[$entrantId] = true;

                if (count($cells) > 1) {
                    $warnings[] = new LeagueWarning(LeagueWarningKind::PlayedTwice, weekId: (string) $weekId, entrantId: (string) $entrantId);
                }
            }
        }

        // Step 2: the fields (J15)
        /** @var array<string, list<StandingRoundScore>> $samePuzzle */
        $samePuzzle = [];
        /** @var array<string, bool> $allNamed */
        $allNamed = [];

        foreach ($weekBest as $weekId => $cells) {
            $named = array_filter($cells, static fn (LeagueRoundCell $cell): bool => $cell->puzzleId !== null);
            $allNamed[$weekId] = count($named) === count($cells);

            foreach ($named as $cell) {
                $samePuzzle[strtolower((string) $cell->puzzleId)][] = $cell->score;
            }

            if ($comparesInField && $named !== [] && $allNamed[$weekId] === false) {
                $warnings[] = new LeagueWarning(LeagueWarningKind::DifferentPuzzles, weekId: (string) $weekId);
            }
        }

        $weekField = static fn (string $weekId): array => array_values(array_map(static fn (LeagueRoundCell $cell): StandingRoundScore => $cell->score, $weekBest[$weekId] ?? []));
        $fieldOf = static function (LeagueRoundCell $cell) use ($comparesInField, $allNamed, $samePuzzle, $weekField): array {
            if ($comparesInField === false) {
                return [];
            }

            return ($allNamed[$cell->weekId] ?? false) && $cell->puzzleId !== null
                ? $samePuzzle[strtolower($cell->puzzleId)]
                : $weekField($cell->weekId);
        };

        // Steps 3-4 per team
        $required = $count->rule->required($weeksCounted, $weeksCounting, $count->params);
        $minWeeks = $count->rule->minWeeksToRank($count->params);
        /** @var list<array{entrant: LeagueEntrantInput, cells: array<string, LeagueWeekCell>, total: null|int, played: int, kept: int, complete: bool, ranked: bool, valued: int}> $built */
        $built = [];

        foreach ($entrants as $entrantId => $entrant) {
            $entrantId = (string) $entrantId;
            /** @var array<string, array{status: LeagueCellStatus, value: null|int, finished: bool, cell: null|LeagueRoundCell, playedTwice: bool}> $weekValues */
            $weekValues = [];
            $played = 0;
            $scores = [];

            foreach ($input->weeks as $position => $week) {
                if (!isset($countedWeeks[$week->id])) {
                    continue;
                }

                $best = $weekBest[$week->id][$entrantId] ?? null;

                if ($best !== null) {
                    $played++;
                    $value = $mode->rule->weekValue($best->score, $fieldOf($best), $mode->params);

                    if ($value === null) {
                        $warnings[] = new LeagueWarning(LeagueWarningKind::UnfinishedWithoutLimit, weekId: $week->id, entrantId: $entrantId, roundId: $best->roundId);
                    }

                    $weekValues[$week->id] = [
                        'status' => $value === null ? LeagueCellStatus::UnfinishedWithoutLimit : LeagueCellStatus::Scored,
                        'value' => $value,
                        'finished' => $best->score->status === StandingScoreStatus::Finished,
                        'cell' => $best,
                        'playedTwice' => count($cellsOf[$entrantId][$week->id] ?? []) > 1,
                    ];
                } elseif ($input->isWaiting($week, $divisionId)) {
                    // A night of the week is not recorded yet - the team's result may still come: no missed-week score (it
                    // is not one of its weeks yet, so mid-season it is listed after the complete ones, like a sum so far)
                    $weekValues[$week->id] = ['status' => LeagueCellStatus::Waiting, 'value' => null, 'finished' => false, 'cell' => null, 'playedTwice' => false];
                } elseif (isset($appears[$entrantId])) {
                    $missed = $missedWeek->rule->missedScore($weekField($week->id), $input->limitsByWeekDivision[LeagueInput::weekDivisionKey($week->id, $divisionId)] ?? null, $missedWeek->params);
                    $value = $mode->rule->missedWeekValue($missed, $comparesInField ? $weekField($week->id) : [], $mode->params);
                    $weekValues[$week->id] = [
                        'status' => $missed !== null && $value !== null ? LeagueCellStatus::MissedScored : LeagueCellStatus::Missed,
                        'value' => $value,
                        'finished' => false,
                        'cell' => null,
                        'playedTwice' => false,
                    ];
                } else {
                    $weekValues[$week->id] = ['status' => LeagueCellStatus::Missed, 'value' => null, 'finished' => false, 'cell' => null, 'playedTwice' => false];
                }

                if ($weekValues[$week->id]['value'] !== null) {
                    $scores[] = [
                        'index' => count($scores),
                        'value' => $weekValues[$week->id]['value'],
                        'finished' => $weekValues[$week->id]['finished'],
                        'order' => $position * 2 + (($weekValues[$week->id]['cell']?->makeUp === true) ? 1 : 0),
                        'weekId' => $week->id,
                    ];
                }
            }

            $valued = count($scores);
            // Played with a substitute that does not count: a missed week as above, marked so
            $substituteMissed = array_filter(
                $substituteOnly[$entrantId] ?? [],
                static fn (string $weekId): bool => in_array($weekValues[$weekId]['status'] ?? null, [LeagueCellStatus::Missed, LeagueCellStatus::MissedScored], true),
                ARRAY_FILTER_USE_KEY,
            );
            $keptIndices = array_flip(CountBest::select(
                array_map(static fn (array $score): array => ['index' => $score['index'], 'value' => $score['value'], 'finished' => $score['finished'], 'order' => $score['order']], $scores),
                $valued >= $required ? $required : $valued,
                $lowerIsBetter,
                $selectorOrder,
            ));
            $keptWeeks = [];
            $keptValues = [];

            foreach ($scores as $score) {
                if (isset($keptIndices[$score['index']])) {
                    $keptWeeks[$score['weekId']] = true;
                    $keptValues[] = $score['value'];
                }
            }

            $total = $valued === 0 ? null : $mode->rule->total(new LeagueTotalContext($keptValues, $played, $weeksCounted, $weeksCounting, $required), $mode->params);
            $complete = $valued >= $required;
            $cells = [];

            foreach ($input->weeks as $week) {
                $weekValue = $weekValues[$week->id] ?? null;

                if ($weekValue === null) {
                    $cells[$week->id] = new LeagueWeekCell(LeagueCellStatus::NotCounted);

                    continue;
                }

                $dropped = $weekValue['value'] !== null && !isset($keptWeeks[$week->id]);
                $cell = $weekValue['cell'];
                $cells[$week->id] = new LeagueWeekCell(
                    status: $dropped ? LeagueCellStatus::Dropped : $weekValue['status'],
                    value: $weekValue['value'],
                    dropped: $dropped,
                    playedTwice: $weekValue['playedTwice'],
                    withSubstitute: ($cell !== null && $cell->withSubstitute) || isset($substituteMissed[$week->id]),
                    oneMissing: $cell !== null && $cell->oneMissing,
                    roundId: $cell?->roundId,
                    puzzleId: $cell?->puzzleId,
                    makeUpForWeekId: $cell !== null && $cell->makeUp ? $week->id : null,
                );
            }

            $built[] = [
                'entrant' => $entrant,
                'cells' => $cells,
                'total' => $total,
                'played' => $played,
                'kept' => count($keptValues),
                'complete' => $complete,
                'ranked' => $total !== null && $played > 0 && $played >= $minWeeks && ($ranksOnlyComplete === false || $complete),
                'valued' => $valued,
            ];
        }

        return new LeagueTable(
            divisionId: $divisionId,
            provisional: $weeksCounted < $weeksCounting,
            weeksCounted: $weeksCounted,
            weeksCounting: $weeksCounting,
            rows: self::ranked($built, $rules, $input, $divisionId, $lowerIsBetter),
            format: $format,
            countedWeekIds: array_keys($countedWeeks),
            seasonWeekIds: $seasonWeekIds,
        );
    }

    /**
     * Step 5: ranked rows by total and the tie-break list (shared places only when everything is equal), then the
     * unranked ones - most weeks valued first, then their total, then the name.
     *
     * @param list<array{entrant: LeagueEntrantInput, cells: array<string, LeagueWeekCell>, total: null|int, played: int, kept: int, complete: bool, ranked: bool, valued: int}> $built
     *
     * @return list<LeagueRow>
     */
    private static function ranked(array $built, LeagueResolvedRules $rules, LeagueInput $input, null|string $divisionId, bool $lowerIsBetter): array
    {
        $row = static fn (array $item, null|int $rank): LeagueRow => new LeagueRow(
            entrantId: $item['entrant']->id,
            rank: $rank,
            complete: $item['complete'],
            total: $item['total'],
            played: $item['played'],
            kept: $item['kept'],
            cells: $item['cells'],
        );
        $unrankedRows = array_map(static fn (array $item): LeagueRow => $row($item, null), $built);
        $context = new LeagueTieBreakContext(
            weekIds: array_map(static fn (LeagueWeekInput $week): string => $week->id, $input->weeks),
            rows: $unrankedRows,
            lowerIsBetter: $lowerIsBetter,
            divisionId: $divisionId,
        );
        $byDirection = static fn (null|int $a, null|int $b): int => match (true) {
            $a === $b => 0,
            $a === null => 1,
            $b === null => -1,
            default => $lowerIsBetter ? $a <=> $b : $b <=> $a,
        };
        $tieBreak = static function (LeagueRow $a, LeagueRow $b) use ($rules, $context): int {
            foreach ($rules->tieBreaks as $tieBreak) {
                $result = $tieBreak->rule->compare($a, $b, $context, $tieBreak->params);

                if ($result !== 0) {
                    return $result;
                }
            }

            return 0;
        };
        $equal = static fn (LeagueRow $a, LeagueRow $b): bool => $byDirection($a->total, $b->total) === 0 && $tieBreak($a, $b) === 0;
        $byName = static fn (array $a, array $b): int => strcasecmp($a['entrant']->name, $b['entrant']->name) ?: strcmp($a['entrant']->id, $b['entrant']->id);

        $rankedItems = array_values(array_filter($built, static fn (array $item): bool => $item['ranked']));
        $others = array_values(array_filter($built, static fn (array $item): bool => $item['ranked'] === false));

        usort($rankedItems, static fn (array $a, array $b): int => $byDirection($a['total'], $b['total'])
            ?: $tieBreak($row($a, null), $row($b, null))
            ?: $byName($a, $b));
        usort($others, static fn (array $a, array $b): int => $b['valued'] <=> $a['valued']
            ?: $byDirection($a['total'], $b['total'])
            ?: $byName($a, $b));

        $rows = [];
        $rank = 0;
        $previous = null;

        foreach ($rankedItems as $position => $item) {
            $current = $row($item, null);
            $rank = $previous !== null && $equal($previous, $current) ? $rank : $position + 1;
            $previous = $current;
            $rows[] = $row($item, $rank);
        }

        foreach ($others as $item) {
            $rows[] = $row($item, null);
        }

        return $rows;
    }

    /**
     * @return list<LeagueWarning>
     */
    private static function rulesWarnings(LeagueResolvedRules $rules): array
    {
        $warnings = array_map(static fn (string $family): LeagueWarning => new LeagueWarning(LeagueWarningKind::UnknownRule, family: $family), $rules->unknownFamilies);

        foreach ($rules->droppedParams as $dropped) {
            [$family, $param] = explode('.', $dropped, 2) + [1 => ''];
            $warnings[] = new LeagueWarning(LeagueWarningKind::RuleParamDropped, family: $family, param: $param);
        }

        if ($rules->newerVersion) {
            $warnings[] = new LeagueWarning(LeagueWarningKind::RulesNewerVersion);
        }

        return $warnings;
    }

    /**
     * @param list<LeagueWarning> $warnings
     *
     * @return list<LeagueWarning>
     */
    private static function unique(array $warnings): array
    {
        $unique = [];

        foreach ($warnings as $warning) {
            $unique[serialize($warning)] ??= $warning;
        }

        return array_values($unique);
    }

    private static function compareResults(StandingRoundScore $a, StandingRoundScore $b): int
    {
        if ($a->result === null || $b->result === null) {
            return 0;
        }

        return OfficialResultsRanking::compare($a->result, $b->result);
    }

    private static function sameId(null|string $a, null|string $b): bool
    {
        return strtolower((string) $a) === strtolower((string) $b);
    }
}
