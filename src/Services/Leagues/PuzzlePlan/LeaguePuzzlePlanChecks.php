<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\PuzzlePlan;

use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlan;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanCell;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanIssue;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanTeam;
use SpeedPuzzling\Web\Value\League\LeaguePuzzlePlanCellState;
use SpeedPuzzling\Web\Value\League\LeaguePuzzlePlanProblemKind;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;

/**
 * What is wrong with a plan and what does not fit (docs/features/leagues/puzzle-plan.md "What the page tells"): counts
 * the copies per night, marks the places in conflict, writes the lines above the plan and lists the nights that lack
 * planned puzzles. Pure. Only what can still change is a conflict - two recorded results with one puzzle are facts.
 */
final class LeaguePuzzlePlanChecks
{
    public static function checked(LeaguePuzzlePlan $plan): LeaguePuzzlePlan
    {
        $used = [];

        foreach (self::cells($plan) as [$team, $cell]) {
            if ($cell->puzzleId !== null && $cell->state->isOnTheNight() && $cell->madeUp === false) {
                $tables = self::tables($plan, $team, $cell);
                $used[$tables][$cell->puzzleId] = ($used[$tables][$cell->puzzleId] ?? 0) + 1;
            }
        }

        [$teams, $issues] = self::conflicts($plan, $used);
        $fillable = LeaguePuzzlePlanOpenPlaces::thatCanBeFilled($plan, $used);

        return new LeaguePuzzlePlan(
            $plan->leagueId,
            $plan->name,
            $plan->category,
            $plan->divisions,
            $plan->weeks,
            $plan->wholeLeague,
            $plan->setsSaved,
            $plan->sets,
            $plan->otherSets,
            $plan->nights,
            $teams,
            $used,
            [...$issues, ...self::whatDoesNotFit($plan, $fillable), ...self::leftOut($plan)],
            self::nightsToPrepare($plan),
            $plan->teamsWithoutDivision,
            count($fillable),
        );
    }

    /**
     * @param array<string, array<string, int>> $used
     * @return array{list<LeaguePuzzlePlanTeam>, list<LeaguePuzzlePlanIssue>}
     */
    private static function conflicts(LeaguePuzzlePlan $plan, array $used): array
    {
        $teams = [];
        $issues = [];
        $over = [];
        $notInSet = [];

        foreach ($plan->teams as $team) {
            $set = $plan->setOf($team);
            $times = array_count_values($team->alsoHad);

            foreach ($team->cells as $cell) {
                if ($cell->puzzleId !== null) {
                    $times[$cell->puzzleId] = ($times[$cell->puzzleId] ?? 0) + 1;
                }
            }

            $cells = [];
            $repeated = [];

            foreach ($team->cells as $weekId => $cell) {
                $conflicts = [];

                if ($cell->puzzleId !== null && $cell->state->isFact() === false) {
                    if ($times[$cell->puzzleId] > 1) {
                        $conflicts[] = LeaguePuzzlePlanProblemKind::Repeat;
                        $repeated[$cell->puzzleId] = true;
                    }

                    $tables = self::tables($plan, $team, $cell);

                    if (!isset($set->puzzles[$cell->puzzleId])) {
                        $conflicts[] = LeaguePuzzlePlanProblemKind::NotInSet;
                        $notInSet[$plan->setKey($team->divisionId)][$cell->puzzleId][(string) $weekId] = true;
                    } elseif ($cell->state->isOnTheNight() && ($used[$tables][$cell->puzzleId] ?? 0) > $set->puzzles[$cell->puzzleId]->copies) {
                        $conflicts[] = LeaguePuzzlePlanProblemKind::OverCopies;
                        $over[$tables . '|' . $cell->puzzleId] ??= new LeaguePuzzlePlanIssue(
                            LeaguePuzzlePlanProblemKind::OverCopies,
                            weekIds: [(string) $weekId],
                            divisionId: $plan->wholeLeague ? null : $team->divisionId,
                            evening: $team->evening,
                            puzzle: $set->puzzles[$cell->puzzleId],
                            needed: $used[$tables][$cell->puzzleId],
                            available: $set->puzzles[$cell->puzzleId]->copies,
                        );
                    }
                }

                $cells[$weekId] = $conflicts !== [] ? $cell->withConflicts($conflicts) : $cell;
            }

            foreach (array_keys($repeated) as $puzzleId) {
                $issues[] = new LeaguePuzzlePlanIssue(
                    LeaguePuzzlePlanProblemKind::Repeat,
                    weekIds: array_map(strval(...), array_keys(array_filter($team->cells, static fn (LeaguePuzzlePlanCell $cell): bool => $cell->puzzleId === (string) $puzzleId))),
                    teamId: $team->id,
                    teamName: $team->name,
                    puzzle: $set->puzzle((string) $puzzleId),
                );
            }

            $teams[] = new LeaguePuzzlePlanTeam($team->id, $team->name, $team->divisionId, $team->evening, $cells, $team->unknownWeekIds, $team->alsoHad, $team->secondRoundIds);
        }

        array_push($issues, ...array_values($over));

        foreach ($notInSet as $setKey => $puzzles) {
            foreach ($puzzles as $puzzleId => $weekIds) {
                $issues[] = new LeaguePuzzlePlanIssue(
                    LeaguePuzzlePlanProblemKind::NotInSet,
                    weekIds: array_map(strval(...), array_keys($weekIds)),
                    divisionId: $setKey !== '' ? (string) $setKey : null,
                    puzzle: $plan->sets[$setKey]->puzzle((string) $puzzleId),
                );
            }
        }

        return [$teams, $issues];
    }

    /**
     * Why places stay empty: a division without puzzles, more teams than copies on a night, more nights than puzzles -
     * and what is left over. Places "Fill" can give a puzzle are no problem.
     *
     * @param array<string, true> $fillable "team id|week id"
     *
     * @return list<LeaguePuzzlePlanIssue>
     */
    private static function whatDoesNotFit(LeaguePuzzlePlan $plan, array $fillable): array
    {
        if (array_all($plan->sets, static fn ($set): bool => $set->puzzles === [])) {
            return [];
        }

        $issues = [];
        $tooManyNights = [];
        $noPuzzles = [];

        foreach ($plan->divisions !== [] ? array_map(strval(...), array_keys($plan->divisions)) : [null] as $divisionId) {
            $ofDivision = array_values(array_filter($plan->teams, static fn (LeaguePuzzlePlanTeam $team): bool => $team->divisionId === $divisionId));
            $puzzles = count(($plan->sets[$plan->setKey($divisionId)] ?? null)->puzzles ?? []);
            $nights = $ofDivision !== [] ? max(array_map(static fn (LeaguePuzzlePlanTeam $team): int => count($team->cells), $ofDivision)) : 0;

            if ($puzzles === 0 && array_any($ofDivision, self::hasOpen(...))) {
                $noPuzzles[(string) $divisionId] = true;
                $issues[] = new LeaguePuzzlePlanIssue(LeaguePuzzlePlanProblemKind::NoPuzzles, divisionId: $divisionId, needed: $nights);
            } elseif ($nights > $puzzles && array_any($ofDivision, self::hasOpen(...))) {
                $tooManyNights[(string) $divisionId] = true;
                $issues[] = new LeaguePuzzlePlanIssue(LeaguePuzzlePlanProblemKind::MoreNights, divisionId: $divisionId, needed: $nights, available: $puzzles, without: $nights - $puzzles);
            }
        }

        /** @var array<string, array{weekId: string, divisionId: null|string, evening: string, teams: int, open: int, stuck: int, stuckExplained: int, copies: int, names: list<string>}> $tables */
        $tables = [];

        foreach (self::cells($plan) as [$team, $cell]) {
            if ($cell->state->isOnTheNight() === false || $cell->madeUp || isset($noPuzzles[(string) $team->divisionId])) {
                continue;
            }

            $key = self::tables($plan, $team, $cell);
            $tables[$key] ??= ['weekId' => $cell->weekId, 'divisionId' => $plan->wholeLeague ? null : $team->divisionId, 'evening' => $team->evening, 'teams' => 0, 'open' => 0, 'stuck' => 0, 'stuckExplained' => 0, 'copies' => $plan->setOf($team)->copiesPerNight(), 'names' => []];
            $tables[$key]['teams']++;

            if ($cell->isOpen()) {
                $tables[$key]['open']++;

                if (!isset($fillable[$team->id . '|' . $cell->weekId])) {
                    $tables[$key]['stuck']++;
                    $tables[$key]['stuckExplained'] += isset($tooManyNights[(string) $team->divisionId]) ? 1 : 0;
                    $tables[$key]['names'][] = $team->name;
                }
            }
        }

        $planned = $plan->isPlanned();

        foreach ($tables as $night) {
            $short = min($night['open'], max(0, $night['teams'] - $night['copies']));
            $left = $night['stuck'] - max($short, $night['stuckExplained']);

            if ($short > 0) {
                $issues[] = new LeaguePuzzlePlanIssue(LeaguePuzzlePlanProblemKind::NightShort, [$night['weekId']], $night['divisionId'], $night['evening'], needed: $night['teams'], available: $night['copies'], without: $short);
            }

            if ($planned && $left > 0) {
                $issues[] = new LeaguePuzzlePlanIssue(LeaguePuzzlePlanProblemKind::NothingLeft, [$night['weekId']], $night['divisionId'], $night['evening'], teamName: count($night['names']) === 1 ? $night['names'][0] : null, without: $left);
            }
        }

        $unknown = array_values(array_filter($plan->teams, static fn (LeaguePuzzlePlanTeam $team): bool => $team->unknownWeekIds !== []));

        if ($unknown !== []) {
            $issues[] = new LeaguePuzzlePlanIssue(
                LeaguePuzzlePlanProblemKind::NightUnknown,
                weekIds: array_values(array_unique(array_merge(...array_map(static fn (LeaguePuzzlePlanTeam $team): array => $team->unknownWeekIds, $unknown)))),
                teamName: count($unknown) === 1 ? $unknown[0]->name : null,
                without: count($unknown),
            );
        }

        return $issues;
    }

    /**
     * What is in no row of the plan - never without a word.
     *
     * @return list<LeaguePuzzlePlanIssue>
     */
    private static function leftOut(LeaguePuzzlePlan $plan): array
    {
        $issues = [];
        $secondNights = [];
        $twice = 0;

        foreach ($plan->teams as $team) {
            $secondNights += array_fill_keys($team->secondRoundIds, true);
            $twice += $team->secondRoundIds !== [] ? 1 : 0;
        }

        if ($twice > 0) {
            $issues[] = new LeaguePuzzlePlanIssue(
                LeaguePuzzlePlanProblemKind::SecondNight,
                teamName: $twice === 1 ? array_find($plan->teams, static fn (LeaguePuzzlePlanTeam $team): bool => $team->secondRoundIds !== [])?->name : null,
                without: $twice,
                // In the season's order
                roundIds: array_map(strval(...), array_keys(array_intersect_key($plan->nights, $secondNights))),
            );
        }

        if ($plan->teamsWithoutDivision > 0) {
            $issues[] = new LeaguePuzzlePlanIssue(LeaguePuzzlePlanProblemKind::NoDivision, without: $plan->teamsWithoutDivision);
        }

        return $issues;
    }

    /**
     * Nights to come that do not hold a planned puzzle, or where everybody would solve all of them. A night where each
     * team picks more than one puzzle, and one with results, is left as it is.
     *
     * @return array<string, list<string>>
     */
    private static function nightsToPrepare(LeaguePuzzlePlan $plan): array
    {
        $planned = [];

        foreach (self::cells($plan) as [, $cell]) {
            if ($cell->puzzleId !== null && ($cell->state === LeaguePuzzlePlanCellState::Upcoming || $cell->state === LeaguePuzzlePlanCellState::Waiting)) {
                $planned[$cell->roundId][$cell->puzzleId] = $cell->puzzleId;
            }
        }

        $nights = [];

        foreach ($plan->nights as $roundId => $night) {
            $missing = array_values(array_diff($planned[$roundId] ?? [], $night->puzzleIds));
            $picksMore = $night->puzzleFormat === RoundPuzzleFormat::Pick->value && $night->isPickOne() === false;
            $wrongFormat = $night->isPickOne() === false && count(array_unique([...$planned[$roundId] ?? [], ...$night->puzzleIds])) > 1;

            if (isset($planned[$roundId]) && $night->recorded === false && $picksMore === false && ($missing !== [] || $wrongFormat)) {
                $nights[(string) $roundId] = $missing;
            }
        }

        return $nights;
    }

    private static function hasOpen(LeaguePuzzlePlanTeam $team): bool
    {
        return array_any($team->cells, static fn (LeaguePuzzlePlanCell $cell): bool => $cell->isOpen() && $cell->state->isOnTheNight());
    }

    private static function tables(LeaguePuzzlePlan $plan, LeaguePuzzlePlanTeam $team, LeaguePuzzlePlanCell $cell): string
    {
        return $plan->nights[$cell->roundId]->tablesKey . '|' . $plan->setKey($team->divisionId);
    }

    /**
     * @return iterable<array{LeaguePuzzlePlanTeam, LeaguePuzzlePlanCell}>
     */
    private static function cells(LeaguePuzzlePlan $plan): iterable
    {
        foreach ($plan->teams as $team) {
            foreach ($team->cells as $cell) {
                yield [$team, $cell];
            }
        }
    }
}
