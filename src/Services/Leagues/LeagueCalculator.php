<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeagueAwardLine;
use SpeedPuzzling\Web\Results\League\LeagueDivisionInput;
use SpeedPuzzling\Web\Results\League\LeagueEntrantInput;
use SpeedPuzzling\Web\Results\League\LeagueGroupInput;
use SpeedPuzzling\Web\Results\League\LeagueGroupTable;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueOverall;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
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
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringMode;
use SpeedPuzzling\Web\Services\OfficialResultsRanking;
use SpeedPuzzling\Web\Value\CountBest;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;
use SpeedPuzzling\Web\Value\League\LeagueRules;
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
 *
 * Score once, show many times (moving-divisions.md "Calculator"): steps 0-2 and every cell's week value are computed
 * once per division (score() - the cell's own (week, division) field, with that division's scoring params:
 * LeagueResolvedRules::scoringFor()); each table then only picks its rows and which of those values it shows (table()).
 * In team mode a table picks exactly what it always did. With divisions from the event (`divisionsFrom: event`) a cell's
 * division is the one its entry had at the event, and the `divisionTables` choice picks the rows and cells.
 *
 * Points by the place in the whole round (moving-divisions.md Part 7, `pointsFrom: whole_round`): only step 2 differs - the
 * field is every division's week cells together (wholeRound(): a team once), so the place, and with it the value, is the
 * one among everybody. The reader counts a week for a division only once it counts for all of them.
 *
 * The overall table (moving-divisions.md Part 3, rule family `overall`, from 2 divisions): every team, each of its weeks
 * with the value it got in the division it played in that week (overall()) - nothing is scored again. Its season = every
 * week of some division's season; a week is counted once it is counted for every division whose season has it. A week a
 * team played nowhere is a missed week valued in the field of the team's division now, else of its latest earlier (then
 * earliest later) result's division. Its own count rule (LeagueResolvedRules::countOfOverall()), the league's tie-breaks;
 * no sides, no awards.
 *
 * @phpstan-type LeagueWeekValue array{status: LeagueCellStatus, value: null|int, finished: bool, cell: LeagueRoundCell, playedTwice: bool}
 * @phpstan-type LeagueScoredDivision array{countedWeeks: array<string, LeagueWeekInput>, seasonWeekIds: list<string>, values: array<string, array<string, LeagueWeekValue>>, substituteOnly: array<string, array<string, true>>, weekFields: array<string, list<StandingRoundScore>>}
 * @phpstan-type LeagueFields array{samePuzzle: array<string, list<StandingRoundScore>>, allNamed: array<string, bool>, mixed: array<string, bool>, weekFields: array<string, list<StandingRoundScore>>}
 * @phpstan-type LeagueShownWeek array{status: LeagueCellStatus, value: null|int, finished: bool, cell: null|LeagueRoundCell, playedTwice: bool, division: null|string}
 * @phpstan-type LeagueBuiltRow array{entrant: LeagueEntrantInput, cells: array<string, LeagueWeekCell>, total: null|int, played: int, kept: int, complete: bool, ranked: bool, valued: int, times: list<int>}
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
        // Divisions from the event (moving-divisions.md Part 1): a result counts in the division its entry had - a team
        // may have results in several; with one division (or none) there is nothing to move between
        $fromEvent = $rules->divisionsFromEvent() && $input->divisions !== [];
        $tables = [];
        $groupTables = [];
        $awards = [];

        // Score once: every cell's week value in its own field - the (week, division) of the result
        $scored = [];
        $wholeRound = $rules->scoresWholeRound() && count($divisionIds) > 1 ? self::wholeRound($rules, $input, $divisionIds, $fromEvent) : null;

        foreach ($divisionIds as $divisionId) {
            $scored[(string) $divisionId] = self::score($rules, $input, $divisionId, $fromEvent, $warnings, $wholeRound);
        }

        if ($fromEvent) {
            self::playedInSeveral($scored, $input, $warnings);
        }

        // Show many times: each table picks its rows and which of those values it shows and keeps
        foreach ($divisionIds as $divisionId) {
            $table = self::table($rules, $input, $divisionId, $scored, $fromEvent);
            $tables[] = $table;

            $sideOfTeam = [];

            if ($fromEvent) {
                // The rows the table shows, each with its own side
                foreach ($table->rows as $row) {
                    $groupId = $input->entrants[$row->entrantId]->groupId ?? null;

                    if ($groupId !== null) {
                        $sideOfTeam[$row->entrantId] = $groupId;
                    }
                }
            } else {
                foreach ($input->entrants as $entrant) {
                    if ($entrant->groupId !== null && self::sameId($entrant->divisionId, $divisionId)) {
                        $sideOfTeam[$entrant->id] = $entrant->groupId;
                    }
                }
            }

            if ($sideOfTeam !== []) {
                $sides = $rules->sides;
                $sideTable = $sides->rule->sides($table, $sideOfTeam, $sideIds, $lowerIsBetter, $sides->params);

                if ($sideTable !== null) {
                    $groupTables[] = new LeagueGroupTable(
                        divisionId: $divisionId,
                        rows: $sideTable->rows,
                        k: $sideTable->k,
                        topBySide: self::topBySide($table, $sideOfTeam, $input->entrants),
                        format: $sides->rule->valueFormat($format, $sides->params),
                    );
                }
            }

            foreach ($rules->awards as $award) {
                $line = $award->rule->award($table, $input, $award->params);
                $awards[] = new LeagueAwardLine($line->key, $line->nameKey, $divisionId, $line->entries, $award->rule->valueFormat($award->params));
            }
        }

        $overall = null;

        if ($rules->hasOverall()) {
            // Across one division there is nothing to add up - the organiser is told, nothing public
            if (count($input->divisions) < 2) {
                $warnings[] = new LeagueWarning(LeagueWarningKind::OverallNeedsDivisions, family: LeagueRules::OVERALL);
            } else {
                $overall = self::overall($rules, $input, $scored);
            }
        }

        return new LeagueResult(tables: $tables, groupTables: $groupTables, awards: $awards, warnings: self::unique($warnings), overall: $overall);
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
     * Steps 0-2 and the week values of one division (null = a league without divisions): which week counts, every
     * team's best cell per counted week, the fields and each cell's week value - computed once, whatever table shows it.
     * In team mode only the division's own teams' cells (and the cell's division must be the team's - as always); with
     * divisions from the event every team's cells whose division is this one.
     *
     * @param list<LeagueWarning> $warnings
     * @param null|LeagueFields $wholeRound the fields of every division together - null = the division's own
     *
     * @return LeagueScoredDivision
     */
    private static function score(LeagueResolvedRules $rules, LeagueInput $input, null|string $divisionId, bool $fromEvent, array &$warnings, null|array $wholeRound): array
    {
        $mode = $rules->scoringFor($divisionId);
        $comparesInField = $mode->rule->comparesInField($mode->params);
        // M per division (S2): a counting week holding regular rounds of other divisions only is not part of this one's season
        $seasonWeekIds = array_values(array_map(
            static fn (LeagueWeekInput $week): string => $week->id,
            array_filter($input->weeks, static fn (LeagueWeekInput $week): bool => $week->countsAtAll && !($input->outsideSeasonByWeekDivision[LeagueInput::weekDivisionKey($week->id, $divisionId)] ?? false)),
        ));
        ['countedWeeks' => $countedWeeks, 'cellsOf' => $cellsOf, 'substituteOnly' => $substituteOnly, 'weekBest' => $weekBest] = self::weekCells($rules, $input, $divisionId, $fromEvent, $warnings);

        // Step 2: the fields (J15)
        $fields = $wholeRound ?? self::fields($weekBest);

        foreach (array_keys($weekBest) as $weekId) {
            if ($comparesInField && $fields['mixed'][$weekId]) {
                $warnings[] = new LeagueWarning(LeagueWarningKind::DifferentPuzzles, weekId: (string) $weekId);
            }
        }

        // The week value of every team's week cell, in its own field
        /** @var array<string, array<string, LeagueWeekValue>> $values */
        $values = [];

        foreach (array_keys($input->entrants) as $entrantId) {
            $entrantId = (string) $entrantId;

            foreach ($input->weeks as $week) {
                $best = $weekBest[$week->id][$entrantId] ?? null;

                if ($best === null) {
                    continue;
                }

                $field = [];

                if ($comparesInField) {
                    $field = ($fields['allNamed'][$best->weekId] ?? false) && $best->puzzleId !== null
                        ? $fields['samePuzzle'][strtolower($best->puzzleId)] ?? $fields['weekFields'][$best->weekId] ?? []
                        : $fields['weekFields'][$best->weekId] ?? [];
                }

                $value = $mode->rule->weekValue($best->score, $field, $mode->params);

                if ($value === null) {
                    $warnings[] = new LeagueWarning(LeagueWarningKind::UnfinishedWithoutLimit, weekId: $week->id, entrantId: $entrantId, roundId: $best->roundId);
                }

                $values[$entrantId][$week->id] = [
                    'status' => $value === null ? LeagueCellStatus::UnfinishedWithoutLimit : LeagueCellStatus::Scored,
                    'value' => $value,
                    'finished' => $best->score->status === StandingScoreStatus::Finished,
                    'cell' => $best,
                    'playedTwice' => count($cellsOf[$entrantId][$week->id] ?? []) > 1,
                ];
            }
        }

        return [
            'countedWeeks' => $countedWeeks,
            'seasonWeekIds' => $seasonWeekIds,
            'values' => $values,
            'substituteOnly' => $substituteOnly,
            'weekFields' => $fields['weekFields'],
        ];
    }

    /**
     * Steps 0-1 of one division: the weeks that count now for it, every team's round cells of it and the best of them per
     * counted week.
     *
     * @param list<LeagueWarning> $warnings
     *
     * @return array{countedWeeks: array<string, LeagueWeekInput>, cellsOf: array<string, array<string, non-empty-list<LeagueRoundCell>>>, substituteOnly: array<string, array<string, true>>, weekBest: array<string, array<string, LeagueRoundCell>>} `weekBest` = week id => team id => its week cell
     */
    private static function weekCells(LeagueResolvedRules $rules, LeagueInput $input, null|string $divisionId, bool $fromEvent, array &$warnings): array
    {
        $count = $rules->count;
        /** @var array<string, LeagueEntrantInput> $entrants */
        $entrants = $fromEvent
            ? $input->entrants
            : array_filter($input->entrants, static fn (LeagueEntrantInput $entrant): bool => self::sameId($entrant->divisionId, $divisionId));
        /** @var array<string, LeagueWeekInput> $countedWeeks */
        $countedWeeks = [];

        foreach ($input->weeks as $week) {
            if ($input->isCounted($week, $divisionId)) {
                $countedWeeks[$week->id] = $week;
            }
        }

        // Step 1: the round cells of the division, by team and week; the best one per counted week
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

        // In the teams' and weeks' order, whatever the order of the cells - the warnings and fields come out the same
        foreach (array_keys($entrants) as $entrantId) {
            foreach (array_keys($countedWeeks) as $weekId) {
                $cells = $cellsOf[$entrantId][$weekId] ?? null;

                if ($cells === null) {
                    continue;
                }

                $weekBest[$weekId][(string) $entrantId] = self::bestCell($cells, $rules->roundRules->order);

                if (count($cells) > 1) {
                    $warnings[] = new LeagueWarning(LeagueWarningKind::PlayedTwice, weekId: (string) $weekId, entrantId: (string) $entrantId);
                }
            }
        }

        return ['countedWeeks' => $countedWeeks, 'cellsOf' => $cellsOf, 'substituteOnly' => $substituteOnly, 'weekBest' => $weekBest];
    }

    /**
     * Step 2: what a week cell is compared with - every cell on its puzzle in any counted week, when every cell of its
     * week names one, else the cells of its week (`mixed` = some name one and some do not).
     *
     * @param array<string, array<string, LeagueRoundCell>> $weekBest week id => team id => its week cell
     *
     * @return LeagueFields
     */
    private static function fields(array $weekBest): array
    {
        $fields = ['samePuzzle' => [], 'allNamed' => [], 'mixed' => [], 'weekFields' => []];

        foreach ($weekBest as $weekId => $cells) {
            $weekId = (string) $weekId;
            $named = array_filter($cells, static fn (LeagueRoundCell $cell): bool => $cell->puzzleId !== null);
            $fields['allNamed'][$weekId] = count($named) === count($cells);
            $fields['mixed'][$weekId] = $named !== [] && $fields['allNamed'][$weekId] === false;
            $fields['weekFields'][$weekId] = array_values(array_map(static fn (LeagueRoundCell $cell): StandingRoundScore => $cell->score, $cells));

            foreach ($named as $cell) {
                $fields['samePuzzle'][strtolower((string) $cell->puzzleId)][] = $cell->score;
            }
        }

        return $fields;
    }

    /**
     * The fields of every division together (moving-divisions.md Part 7): a team once a week - with results in two
     * divisions of one week (the organiser's slip) its better one takes the place.
     *
     * @param list<null|string> $divisionIds
     *
     * @return LeagueFields
     */
    private static function wholeRound(LeagueResolvedRules $rules, LeagueInput $input, array $divisionIds, bool $fromEvent): array
    {
        // Told when each division is scored
        $warnings = [];
        /** @var array<string, array<string, LeagueRoundCell>> $weekBest */
        $weekBest = [];

        foreach ($divisionIds as $divisionId) {
            foreach (self::weekCells($rules, $input, $divisionId, $fromEvent, $warnings)['weekBest'] as $weekId => $cells) {
                foreach ($cells as $entrantId => $cell) {
                    $other = $weekBest[$weekId][$entrantId] ?? null;
                    $weekBest[$weekId][$entrantId] = $other === null ? $cell : self::bestCell([$other, $cell], $rules->roundRules->order);
                }
            }
        }

        return self::fields($weekBest);
    }

    /**
     * Divisions from the event: a team with results in two divisions of one week (the organiser's slip - one entry each
     * night) - each division keeps its own value, the organiser is told.
     *
     * @param array<string, LeagueScoredDivision> $scored
     * @param list<LeagueWarning> $warnings
     */
    private static function playedInSeveral(array $scored, LeagueInput $input, array &$warnings): void
    {
        foreach (array_keys($input->entrants) as $entrantId) {
            foreach ($input->weeks as $week) {
                $divisions = array_filter($scored, static fn (array $division): bool => isset($division['values'][(string) $entrantId][$week->id]));

                if (count($divisions) > 1) {
                    $warnings[] = new LeagueWarning(LeagueWarningKind::PlayedTwice, weekId: $week->id, entrantId: (string) $entrantId);
                }
            }
        }
    }

    /**
     * Steps 3-5 of one division's table over the values scored once (score()): its rows - in team mode the division's
     * teams; with divisions from the event by the `divisionTables` choice - and per row and counted week the value it
     * shows: its own, a value earned in another division (`now_all`, marked with that division), "played in another
     * division" (marked, valued as a missed week without a score - 0 in points modes, nothing in time modes), waiting, or
     * a missed week.
     *
     * @param array<string, LeagueScoredDivision> $scored division key => what score() made of it
     */
    private static function table(LeagueResolvedRules $rules, LeagueInput $input, null|string $divisionId, array $scored, bool $fromEvent): LeagueTable
    {
        $mode = $rules->scoringFor($divisionId);
        $count = $rules->count;
        $missedWeek = $rules->missedWeek;
        $format = $mode->rule->valueFormat($mode->params);
        $lowerIsBetter = $mode->rule->lowerIsBetter($mode->params);
        $comparesInField = $mode->rule->comparesInField($mode->params);
        $selectorOrder = $comparesInField ? StandingOrder::TotalOnly : $rules->roundRules->order;
        $choice = $rules->divisionTables;
        $own = $scored[(string) $divisionId];
        $countedWeeks = $own['countedWeeks'];
        $seasonWeekIds = $own['seasonWeekIds'];
        $weeksCounting = count($seasonWeekIds);
        $weeksCounted = count($countedWeeks);
        $weekField = static fn (string $weekId): array => $own['weekFields'][$weekId] ?? [];
        $others = array_filter($scored, static fn (string $key): bool => $key !== (string) $divisionId, ARRAY_FILTER_USE_KEY);

        /** @var array<string, LeagueEntrantInput> $entrants */
        $entrants = array_filter($input->entrants, static function (LeagueEntrantInput $entrant) use ($divisionId, $fromEvent, $choice, $own): bool {
            if (self::sameId($entrant->divisionId, $divisionId)) {
                return true;
            }

            // Everyone who played in it, from their first result in it
            return $fromEvent && $choice->rowsAreTeamsNow() === false && isset($own['values'][$entrant->id]);
        });

        // Steps 3-4 per team
        $required = $count->rule->required($weeksCounted, $weeksCounting, $count->params);
        $minWeeks = $count->rule->minWeeksToRank($count->params);
        /** @var list<LeagueBuiltRow> $built */
        $built = [];

        foreach ($entrants as $entrantId => $entrant) {
            $entrantId = (string) $entrantId;
            /** @var array<string, LeagueShownWeek> $weekValues */
            $weekValues = [];
            $played = 0;
            // Whether the team has a value this table shows in some counted week (else a missed week scores nothing)
            $appears = isset($own['values'][$entrantId]);
            $substituteOnly = $own['substituteOnly'][$entrantId] ?? [];

            if ($fromEvent && $choice->showsEveryDivision()) {
                foreach ($others as $other) {
                    $appears = $appears || array_intersect_key($other['values'][$entrantId] ?? [], $countedWeeks) !== [];
                    $substituteOnly += $other['substituteOnly'][$entrantId] ?? [];
                }
            }

            foreach ($input->weeks as $week) {
                if (!isset($countedWeeks[$week->id])) {
                    continue;
                }

                $value = $own['values'][$entrantId][$week->id] ?? null;
                $mark = $fromEvent && $choice->showsEveryDivision() && $value !== null ? $divisionId : null;
                $elsewhere = null;

                if ($value === null && $fromEvent) {
                    foreach ($others as $otherId => $other) {
                        if (isset($other['values'][$entrantId][$week->id])) {
                            $elsewhere = (string) $otherId;

                            break;
                        }
                    }
                }

                if ($value !== null) {
                    $played++;
                    $weekValues[$week->id] = $value + ['division' => $mark];
                } elseif ($elsewhere !== null && $choice->showsEveryDivision()) {
                    $played++;
                    $weekValues[$week->id] = $others[$elsewhere]['values'][$entrantId][$week->id] + ['division' => $elsewhere];
                } elseif ($elsewhere !== null) {
                    // Played in another division that week: its mark, valued as a missed week without a score
                    $weekValues[$week->id] = [
                        'status' => LeagueCellStatus::PlayedElsewhere,
                        'value' => $mode->rule->missedWeekValue(null, $comparesInField ? $weekField($week->id) : [], $mode->params),
                        'finished' => false,
                        'cell' => null,
                        'playedTwice' => false,
                        'division' => $elsewhere,
                    ];
                } elseif ($input->isWaiting($week, $divisionId)) {
                    // A night of the week is not recorded yet - the team's result may still come: no missed-week score (it
                    // is not one of its weeks yet, so mid-season it is listed after the complete ones, like a sum so far)
                    $weekValues[$week->id] = ['status' => LeagueCellStatus::Waiting, 'value' => null, 'finished' => false, 'cell' => null, 'playedTwice' => false, 'division' => null];
                } elseif ($appears) {
                    $missed = $missedWeek->rule->missedScore($weekField($week->id), $input->limitsByWeekDivision[LeagueInput::weekDivisionKey($week->id, $divisionId)] ?? null, $missedWeek->params);
                    $missedValue = $mode->rule->missedWeekValue($missed, $comparesInField ? $weekField($week->id) : [], $mode->params);
                    $weekValues[$week->id] = [
                        'status' => $missed !== null && $missedValue !== null ? LeagueCellStatus::MissedScored : LeagueCellStatus::Missed,
                        'value' => $missedValue,
                        'finished' => false,
                        'cell' => null,
                        'playedTwice' => false,
                        'division' => null,
                    ];
                } else {
                    $weekValues[$week->id] = ['status' => LeagueCellStatus::Missed, 'value' => null, 'finished' => false, 'cell' => null, 'playedTwice' => false, 'division' => null];
                }
            }

            $built[] = self::built($entrant, $weekValues, $substituteOnly, $played, $input, $mode, $required, $minWeeks, $weeksCounted, $weeksCounting, $selectorOrder);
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
     * Steps 4-5 of one row over the weeks a table shows (`$weekValues` = its counted weeks): the kept weeks, the total,
     * whether it is complete and ranked, and every week's cell - shared by the division tables and the overall.
     *
     * @param array<string, LeagueShownWeek> $weekValues by week id - the counted weeks only
     * @param array<string, true> $substituteOnly week id => a night played with a substitute that does not count
     * @param LeagueResolvedRule<LeagueScoringMode> $mode
     *
     * @return LeagueBuiltRow
     */
    private static function built(LeagueEntrantInput $entrant, array $weekValues, array $substituteOnly, int $played, LeagueInput $input, LeagueResolvedRule $mode, int $required, int $minWeeks, int $weeksCounted, int $weeksCounting, StandingOrder $selectorOrder): array
    {
        $lowerIsBetter = $mode->rule->lowerIsBetter($mode->params);
        $ranksOnlyComplete = $mode->rule->ranksOnlyComplete($mode->params);
        $scores = [];

        foreach ($input->weeks as $position => $week) {
            $weekValue = $weekValues[$week->id] ?? null;

            if ($weekValue !== null && $weekValue['value'] !== null) {
                $scores[] = [
                    'index' => count($scores),
                    'value' => $weekValue['value'],
                    'finished' => $weekValue['finished'],
                    'order' => $position * 2 + (($weekValue['cell']?->makeUp === true) ? 1 : 0),
                    'weekId' => $week->id,
                ];
            }
        }

        $valued = count($scores);
        // Played with a substitute that does not count: a missed week as above, marked so
        $substituteMissed = array_filter(
            $substituteOnly,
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
        // The solving times of the finished results the row shows (dropped weeks too) - for a tie-break, never shown
        $times = [];

        foreach ($input->weeks as $week) {
            $weekValue = $weekValues[$week->id] ?? null;

            if ($weekValue === null) {
                $cells[$week->id] = new LeagueWeekCell(LeagueCellStatus::NotCounted);

                continue;
            }

            $dropped = $weekValue['value'] !== null && !isset($keptWeeks[$week->id]);
            $cell = $weekValue['cell'];

            if ($cell !== null && $cell->score->status === StandingScoreStatus::Finished && $cell->score->timeSeconds !== null) {
                $times[] = $cell->score->timeSeconds;
            }

            $cells[$week->id] = new LeagueWeekCell(
                // "Played in another division" stays what it is, kept or not
                status: $dropped && $weekValue['status'] !== LeagueCellStatus::PlayedElsewhere ? LeagueCellStatus::Dropped : $weekValue['status'],
                value: $weekValue['value'],
                dropped: $dropped,
                playedTwice: $weekValue['playedTwice'],
                withSubstitute: ($cell !== null && $cell->withSubstitute) || isset($substituteMissed[$week->id]),
                roundId: $cell?->roundId,
                puzzleId: $cell?->puzzleId,
                makeUpForWeekId: $cell !== null && $cell->makeUp ? $week->id : null,
                oneMissing: $cell !== null && $cell->oneMissing,
                divisionId: $weekValue['division'],
            );
        }

        return [
            'entrant' => $entrant,
            'cells' => $cells,
            'total' => $total,
            'played' => $played,
            'kept' => count($keptValues),
            'complete' => $complete,
            'ranked' => $total !== null && $played > 0 && $played >= $minWeeks && ($ranksOnlyComplete === false || $complete),
            'valued' => $valued,
            'times' => $times,
        ];
    }

    /**
     * The overall table (moving-divisions.md Part 3): every team; per week counted for the overall the value the team got
     * in the division it played in that week - its division now first when it played in two - marked with that division;
     * a week its reference division (referenceDivision()) has no night in and it played nowhere is not counted for it -
     * its count rule asks only the weeks of that division's season (and the weeks it played elsewhere); a week it waits
     * for (organiser view: a night of the week not recorded yet in some division) is waiting; a week it played nowhere is
     * a missed week in the field of its reference division. Kept by the overall's count rule, totalled by the league's
     * scoring mode, ranked by the league's tie-breaks.
     *
     * @param array<string, LeagueScoredDivision> $scored division id => what score() made of it
     */
    private static function overall(LeagueResolvedRules $rules, LeagueInput $input, array $scored): LeagueOverall
    {
        $overallRule = $rules->overall;
        assert($overallRule !== null);
        $mode = $rules->scoring;
        $count = $rules->countOfOverall();
        $missedWeek = $rules->missedWeek;
        $comparesInField = $mode->rule->comparesInField($mode->params);
        $selectorOrder = $comparesInField ? StandingOrder::TotalOnly : $rules->roundRules->order;
        $divisionIds = array_map(static fn (LeagueDivisionInput $division): string => $division->id, $input->divisions);

        // Which weeks it has: every week of some division's season; counted once counted for every division that has it
        $seasonWeekIds = [];
        $countedWeeks = [];

        foreach ($input->weeks as $week) {
            $holders = array_filter($divisionIds, static fn (string $divisionId): bool => in_array($week->id, $scored[$divisionId]['seasonWeekIds'], true));

            if ($holders === []) {
                continue;
            }

            $seasonWeekIds[] = $week->id;

            if (array_filter($holders, static fn (string $divisionId): bool => !isset($scored[$divisionId]['countedWeeks'][$week->id])) === []) {
                $countedWeeks[$week->id] = $week;
            }
        }

        $weeksCounting = count($seasonWeekIds);
        $weeksCounted = count($countedWeeks);
        $required = $count->rule->required($weeksCounted, $weeksCounting, $count->params);
        $minWeeks = $count->rule->minWeeksToRank($count->params);
        /** @var list<LeagueBuiltRow> $built */
        $built = [];

        foreach ($input->entrants as $entrantId => $entrant) {
            $entrantId = (string) $entrantId;
            // The team's division now first: a week played in two divisions shows (and keeps) that one
            $order = $entrant->divisionId !== null && in_array(strtolower($entrant->divisionId), $divisionIds, true)
                ? [strtolower($entrant->divisionId), ...array_values(array_filter($divisionIds, static fn (string $id): bool => $id !== strtolower((string) $entrant->divisionId)))]
                : $divisionIds;
            /** @var array<string, string> $playedIn week id => the division of the value shown */
            $playedIn = [];
            $substituteOnly = [];

            foreach ($order as $divisionId) {
                foreach (array_keys($scored[$divisionId]['values'][$entrantId] ?? []) as $weekId) {
                    if (isset($countedWeeks[(string) $weekId])) {
                        $playedIn[(string) $weekId] ??= $divisionId;
                    }
                }

                $substituteOnly += $scored[$divisionId]['substituteOnly'][$entrantId] ?? [];
            }

            // A week its reference division has no night in (outside that division's season) and it played nowhere is
            // not counted for the team - neither missed nor required; a week its division has but it played nowhere
            // stays missed
            $outside = [];

            foreach ($input->weeks as $week) {
                if (!in_array($week->id, $seasonWeekIds, true) || isset($playedIn[$week->id])) {
                    continue;
                }

                $reference = self::referenceDivision($entrant, $week, $input, $playedIn, $divisionIds);

                if ($reference !== null && !in_array($week->id, $scored[$reference]['seasonWeekIds'], true)) {
                    $outside[$week->id] = true;
                }
            }

            $teamWeeksCounting = $weeksCounting - count($outside);
            $teamWeeksCounted = $weeksCounted - count(array_intersect_key($outside, $countedWeeks));
            $teamRequired = $outside === [] ? $required : $count->rule->required($teamWeeksCounted, $teamWeeksCounting, $count->params);

            /** @var array<string, LeagueShownWeek> $weekValues */
            $weekValues = [];
            $played = 0;

            foreach ($input->weeks as $week) {
                if (!isset($countedWeeks[$week->id]) || isset($outside[$week->id])) {
                    continue;
                }

                $divisionId = $playedIn[$week->id] ?? null;

                if ($divisionId !== null) {
                    $played++;
                    $playedTwice = count(array_filter($divisionIds, static fn (string $id): bool => isset($scored[$id]['values'][$entrantId][$week->id]))) > 1;
                    $value = $scored[$divisionId]['values'][$entrantId][$week->id];
                    $weekValues[$week->id] = ['playedTwice' => $value['playedTwice'] || $playedTwice] + $value + ['division' => $divisionId];

                    continue;
                }

                if (array_filter($divisionIds, static fn (string $id): bool => $input->isWaiting($week, $id)) !== []) {
                    $weekValues[$week->id] = ['status' => LeagueCellStatus::Waiting, 'value' => null, 'finished' => false, 'cell' => null, 'playedTwice' => false, 'division' => null];

                    continue;
                }

                $reference = $playedIn !== [] ? self::referenceDivision($entrant, $week, $input, $playedIn, $divisionIds) : null;

                if ($reference === null) {
                    // Never played in the league's counted weeks: nothing to value a missed week by
                    $weekValues[$week->id] = ['status' => LeagueCellStatus::Missed, 'value' => null, 'finished' => false, 'cell' => null, 'playedTwice' => false, 'division' => null];

                    continue;
                }

                $field = $scored[$reference]['weekFields'][$week->id] ?? [];
                $referenceMode = $rules->scoringFor($reference);
                $missed = $missedWeek->rule->missedScore($field, $input->limitsByWeekDivision[LeagueInput::weekDivisionKey($week->id, $reference)] ?? null, $missedWeek->params);
                $missedValue = $referenceMode->rule->missedWeekValue($missed, $comparesInField ? $field : [], $referenceMode->params);
                $weekValues[$week->id] = [
                    'status' => $missed !== null && $missedValue !== null ? LeagueCellStatus::MissedScored : LeagueCellStatus::Missed,
                    'value' => $missedValue,
                    'finished' => false,
                    'cell' => null,
                    'playedTwice' => false,
                    // A missed week valued in a division's field carries no mark - nothing was played there
                    'division' => null,
                ];
            }

            $built[] = self::built($entrant, $weekValues, $substituteOnly, $played, $input, $mode, $teamRequired, $minWeeks, $teamWeeksCounted, $teamWeeksCounting, $selectorOrder);
        }

        $table = new LeagueTable(
            divisionId: null,
            provisional: $weeksCounted < $weeksCounting,
            weeksCounted: $weeksCounted,
            weeksCounting: $weeksCounting,
            rows: self::ranked($built, $rules, $input, null, $mode->rule->lowerIsBetter($mode->params)),
            format: $mode->rule->valueFormat($mode->params),
            countedWeekIds: array_keys($countedWeeks),
            seasonWeekIds: $seasonWeekIds,
        );

        return new LeagueOverall(
            table: $table,
            name: $overallRule->rule->name($overallRule->params),
            first: $overallRule->rule->first($overallRule->params),
            marks: $overallRule->rule->marks($overallRule->params),
        );
    }

    /**
     * The division whose field values a week a team played nowhere (the overall table): its division now, else the
     * division of its latest result before that week, else of its first result after it.
     *
     * @param array<string, string> $playedIn week id => the division of the team's value that week
     * @param list<string> $divisionIds
     */
    private static function referenceDivision(LeagueEntrantInput $entrant, LeagueWeekInput $week, LeagueInput $input, array $playedIn, array $divisionIds): null|string
    {
        if ($entrant->divisionId !== null && in_array(strtolower($entrant->divisionId), $divisionIds, true)) {
            return strtolower($entrant->divisionId);
        }

        $earlier = null;
        $later = null;

        foreach ($input->weeks as $other) {
            if (!isset($playedIn[$other->id])) {
                continue;
            }

            if ($other->position < $week->position) {
                $earlier = $playedIn[$other->id];
            } elseif ($other->position > $week->position) {
                $later ??= $playedIn[$other->id];
            }
        }

        return $earlier ?? $later;
    }

    /**
     * Step 5: ranked rows by total and the tie-break list (shared places only when everything is equal), then the
     * unranked ones - most weeks valued first, then their total, then the name.
     *
     * @param list<LeagueBuiltRow> $built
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
            finishedTimes: array_combine(
                array_map(static fn (array $item): string => $item['entrant']->id, $built),
                array_map(static fn (array $item): array => $item['times'], $built),
            ),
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
