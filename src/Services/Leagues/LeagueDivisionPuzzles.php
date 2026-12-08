<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeagueDivisionPuzzleDecision;
use SpeedPuzzling\Web\Results\League\LeagueDivisionPuzzleResolution;
use SpeedPuzzling\Web\Results\League\LeagueNightPuzzles;
use SpeedPuzzling\Web\Results\League\LeaguePuzzleTime;
use SpeedPuzzling\Web\Results\League\LeaguePuzzleTopTime;
use SpeedPuzzling\Web\Value\League\LeagueDivisionPuzzleSource;
use SpeedPuzzling\Web\Value\StandingScoreStatus;

/**
 * Which puzzles each division of a league shows under "Puzzles this season" (docs/features/leagues/README.md "Puzzles
 * per division") - pure, static; LeagueReader feeds it what its view may read:
 *
 * 1. a puzzle of a night mapped to one division only is that division's (Night);
 * 2. a puzzle of a night shared by several divisions is a division's once a team of it has a result on it (Results) -
 *    the view's cells, so publicly only published nights of public events;
 * 3. the organiser's choice per division and puzzle (shown / not shown) wins over both; a choice for a puzzle no night
 *    holds is ignored;
 * 4. a shared night's puzzle nobody decided - no division shows it, no team has a time on it, the organiser chose
 *    nothing for it in any division - is "not assigned yet" (one kept out on purpose is decided).
 *
 * A hidden puzzle (a secret not revealed yet - the caller decides for its view) is left out entirely. Order: by the
 * first night a puzzle appears in, then the round's order; one entry per puzzle per division.
 */
final class LeagueDivisionPuzzles
{
    public const int TOP_TIMES = 3;

    /**
     * @param list<string> $divisionIds every division of the league ('' = a league without divisions)
     * @param list<LeagueNightPuzzles> $nights in the season's order
     * @param list<array{0: string, 1: string}> $results [division id, puzzle id] of every result the view reads
     * @param array<string, bool> $choices "division id|puzzle id" => shown
     * @param array<string, true> $hiddenPuzzleIds left out entirely
     */
    public static function resolve(array $divisionIds, array $nights, array $results, array $choices, array $hiddenPuzzleIds = []): LeagueDivisionPuzzleResolution
    {
        $order = [];
        /** @var array<string, array<string, true>> $night puzzle id => division id => true (a single-division night) */
        $night = [];
        /** @var array<string, array<string, true>> $shared puzzle id => division id => true (the divisions of its shared nights) */
        $shared = [];

        foreach ($nights as $item) {
            $divisions = array_values(array_unique($item->divisionIds));

            foreach ($item->puzzleIds as $puzzleId) {
                if (isset($hiddenPuzzleIds[$puzzleId])) {
                    continue;
                }

                $order[$puzzleId] = true;

                if (count($divisions) === 1) {
                    $night[$puzzleId][$divisions[0]] = true;
                } else {
                    foreach ($divisions as $divisionId) {
                        $shared[$puzzleId][$divisionId] = true;
                    }
                }
            }
        }

        /** @var array<string, array<string, true>> $played puzzle id => division id => true */
        $played = [];

        foreach ($results as [$divisionId, $puzzleId]) {
            if (isset($order[$puzzleId])) {
                $played[$puzzleId][$divisionId] = true;
            }
        }

        $decisions = [];
        $notAssigned = [];

        foreach (array_keys($order) as $puzzleId) {
            $puzzleId = (string) $puzzleId;
            $shownAnywhere = false;

            foreach ($divisionIds as $divisionId) {
                $automatic = match (true) {
                    isset($night[$puzzleId][$divisionId]) => LeagueDivisionPuzzleSource::Night,
                    // Only a division sharing a night of the puzzle - a time from anywhere else never moves it
                    isset($played[$puzzleId][$divisionId], $shared[$puzzleId][$divisionId]) => LeagueDivisionPuzzleSource::Results,
                    default => null,
                };
                $decision = new LeagueDivisionPuzzleDecision($automatic, $choices[$divisionId . '|' . $puzzleId] ?? null);
                $decisions[$divisionId][$puzzleId] = $decision;
                $shownAnywhere = $shownAnywhere || $decision->shown();
            }

            // "Not assigned yet" = a puzzle of a shared night nobody decided: no division shows it, no team has a time on
            // it and the organiser chose nothing for it in any division (a puzzle kept out on purpose is decided)
            if ($shownAnywhere || !isset($shared[$puzzleId]) || isset($played[$puzzleId])) {
                continue;
            }

            if (array_any($divisionIds, static fn (string $divisionId): bool => isset($choices[$divisionId . '|' . $puzzleId]))) {
                continue;
            }

            $notAssigned[] = $puzzleId;

            foreach (array_keys($shared[$puzzleId]) as $divisionId) {
                if (isset($decisions[$divisionId][$puzzleId])) {
                    $decisions[$divisionId][$puzzleId] = new LeagueDivisionPuzzleDecision(null, null, notAssigned: true);
                }
            }
        }

        return new LeagueDivisionPuzzleResolution(array_map(strval(...), array_keys($order)), $decisions, $notAssigned);
    }

    /**
     * The fastest teams of each division on each puzzle: finished results only, a team once (its best - on equal times
     * its earlier night), fastest first, equal times share the place and the earlier night comes first; at most $limit.
     * Teams the viewer may not see ($skipped - a blocked member) are ranked like the others, then left out so the next
     * moves up, keeping its place (like the table and the sides' best teams).
     *
     * @param list<LeaguePuzzleTime> $times
     * @param array<string, true> $skipped team ids
     * @return array<string, array<string, list<LeaguePuzzleTopTime>>> division id => puzzle id => top times
     */
    public static function topTimes(array $times, int $limit = self::TOP_TIMES, array $skipped = []): array
    {
        /** @var array<string, array<string, array<string, LeaguePuzzleTime>>> $best division => puzzle => team => its best */
        $best = [];

        foreach ($times as $time) {
            if ($time->score->status !== StandingScoreStatus::Finished || $time->score->scoreSeconds === null) {
                continue;
            }

            $current = $best[$time->divisionId][$time->puzzleId][$time->entrantId] ?? null;

            if ($current === null || self::compare($time, $current) < 0) {
                $best[$time->divisionId][$time->puzzleId][$time->entrantId] = $time;
            }
        }

        $top = [];

        foreach ($best as $divisionId => $puzzles) {
            foreach ($puzzles as $puzzleId => $teams) {
                $sorted = array_values($teams);
                usort($sorted, self::compare(...));
                $rows = [];

                foreach ($sorted as $index => $time) {
                    $seconds = (int) $time->score->scoreSeconds;
                    $previous = $rows[$index - 1] ?? null;
                    $rows[] = new LeaguePuzzleTopTime($previous !== null && $previous->seconds === $seconds ? $previous->place : $index + 1, $time->entrantId, $seconds);
                }

                $rows = array_values(array_filter($rows, static fn (LeaguePuzzleTopTime $row): bool => !isset($skipped[$row->entrantId])));
                $top[(string) $divisionId][(string) $puzzleId] = array_slice($rows, 0, max(0, $limit));
            }
        }

        return $top;
    }

    private static function compare(LeaguePuzzleTime $a, LeaguePuzzleTime $b): int
    {
        return [$a->score->scoreSeconds, $a->nightOrder, $a->entrantId] <=> [$b->score->scoreSeconds, $b->nightOrder, $b->entrantId];
    }
}
