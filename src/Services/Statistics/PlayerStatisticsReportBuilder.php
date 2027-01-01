<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Statistics;

use DateTimeImmutable;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Services\PlayersToday;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\Statistics\OverallStatistics;
use SpeedPuzzling\Web\Value\Statistics\PerCategoryStatistics;
use SpeedPuzzling\Web\Value\Statistics\PlayerStatisticsReport;
use SpeedPuzzling\Web\Value\Statistics\StatisticsActivityBucket;
use SpeedPuzzling\Web\Value\Statistics\StatisticsBrandRow;
use SpeedPuzzling\Web\Value\Statistics\StatisticsFilters;
use SpeedPuzzling\Web\Value\Statistics\StatisticsMix;
use SpeedPuzzling\Web\Value\Statistics\StatisticsPeriod;
use SpeedPuzzling\Web\Value\Statistics\StatisticsPersonalBest;
use SpeedPuzzling\Web\Value\Statistics\StatisticsRecords;
use SpeedPuzzling\Web\Value\Statistics\StatisticsScope;
use SpeedPuzzling\Web\Value\Statistics\StatisticsSizeRow;
use SpeedPuzzling\Web\Value\Statistics\StatisticsTotals;

/**
 * Builds the statistics page (docs/features/player-statistics.md) from the player's results up to the end of the
 * period - one solo and one pair/team statement, the same rows the profile lists (blocked players, photo visibility
 * and secret pictures already applied there). What counts is PerCategoryStatistics' rule, never a copy of it: the
 * totals, sizes and brands come from it; the activity buckets, personal bests, mix and records add to it with the
 * same exclusions (a suspicious result counts nowhere, an unfinished one is no solve, a result known only to its
 * month or year is on no day).
 */
readonly final class PlayerStatisticsReportBuilder
{
    public const int RECORDS_FROM_SOLVES = 3;

    public function __construct(
        private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        private PlayersToday $playersToday,
    ) {
    }

    public function build(
        string $playerId,
        StatisticsPeriod $period,
        StatisticsScope $scope,
        StatisticsFilters $filters,
        bool $withHistory,
    ): PlayerStatisticsReport {
        // A member's page reads everything up to the end of the period: the period itself, the one before it (the
        // comparison), and what came before (personal bests, new brands, puzzles solved again). A free viewer's page
        // shows none of those and reads the period only. Results without a finished date were never on the page with
        // a period and stay off it.
        $loadFrom = $withHistory ? null : $period->from;
        $solo = $this->getPlayerSolvedPuzzles->soloByPlayerId($playerId, $loadFrom, $period->to);
        $groups = $this->getPlayerSolvedPuzzles->groupByPlayerId($playerId, $loadFrom, $period->to);

        /** @var array<'solo'|'duo'|'team', list<SolvedPuzzle>> $allByType */
        $allByType = [
            'solo' => array_values($solo),
            'duo' => array_values($groups['duo']),
            'team' => array_values($groups['team']),
        ];

        // The filter sheet offers what the period has in every scope, before any filter - with its counts; the scope
        // chips are the puzzling types the period has before any filter (a filter matching nothing keeps them)
        $sizeOptions = [];
        $brandOptions = [];
        $optionCounts = ['first_tries' => 0, 'unboxed' => 0, 'events' => 0, 'home' => 0, 'timed' => 0, 'relax' => 0];
        $typesInPeriod = [];

        foreach ($allByType as $type => $results) {
            foreach ($results as $result) {
                if ($result->suspicious || $result->isSolve() === false || !$period->contains(self::dateOf($result))) {
                    continue;
                }

                $typesInPeriod[$type] = true;
                $sizeOptions[$result->piecesCount] = ($sizeOptions[$result->piecesCount] ?? 0) + 1;
                $brandOptions[$result->manufacturerName] = ($brandOptions[$result->manufacturerName] ?? 0) + 1;
                $optionCounts['first_tries'] += $result->firstAttempt ? 1 : 0;
                $optionCounts['unboxed'] += $result->unboxed ? 1 : 0;
                $optionCounts[$result->competitionId !== null ? 'events' : 'home']++;
                $optionCounts['timed'] += $result->time !== null ? 1 : 0;
                $optionCounts['relax'] += $result->isRelax() ? 1 : 0;
            }
        }

        /** @var array<'solo'|'duo'|'team', list<SolvedPuzzle>> $filtered */
        $filtered = array_map(
            static fn (array $results): array => array_values(array_filter($results, $filters->matches(...))),
            $allByType,
        );

        $inPeriod = array_map(fn (array $results): array => $this->within($results, $period), $filtered);
        $today = $this->playersToday->of($playerId);
        $previous = $withHistory ? $period->comparison($today) : null;

        $categories = [];
        foreach (['solo', 'duo', 'team'] as $type) {
            $categories[$type] = new PerCategoryStatistics($inPeriod[$type]);
        }

        $scopeCounts = [
            'solo' => $categories['solo']->solvedPuzzle->count,
            'pair' => $categories['duo']->solvedPuzzle->count,
            'team' => $categories['team']->solvedPuzzle->count,
        ];
        $scopeCounts = ['all' => array_sum($scopeCounts)] + $scopeCounts;

        $types = $scope->puzzlingTypes();
        $scopedCategories = array_map(static fn (string $type): PerCategoryStatistics => $categories[$type], $types);
        $overall = new OverallStatistics(...$scopedCategories);

        $scopedPeriod = array_merge(...array_map(static fn (string $type): array => $inPeriod[$type], $types));
        $scopedBefore = array_merge(...array_map(
            static fn (string $type): array => array_values(array_filter(
                $filtered[$type],
                static fn (SolvedPuzzle $result): bool => self::dateOf($result) < $period->from,
            )),
            $types,
        ));

        $totals = $this->totals($overall, $scopedCategories, $scopedPeriod);
        $previousTotals = null;

        if ($previous !== null) {
            $previousCategories = array_map(
                fn (string $type): PerCategoryStatistics => new PerCategoryStatistics($this->within($filtered[$type], $previous)),
                $types,
            );
            $previousTotals = $this->totals(
                new OverallStatistics(...$previousCategories),
                $previousCategories,
                array_merge(...array_map(fn (string $type): array => $this->within($filtered[$type], $previous), $types)),
            );
        }

        arsort($sizeOptions);
        arsort($brandOptions);

        // What the owner's own fields count over (docs/features/own-field-filters.md F6): the shown results, or - with a
        // filter by own fields on - the ones every other filter keeps
        $beforeOwnFields = $scopedPeriod;

        if ($filters->onlyResults !== null) {
            $others = $filters->withOnlyResults(null);
            $beforeOwnFields = array_merge(...array_map(
                fn (string $type): array => $this->within(array_values(array_filter($allByType[$type], $others->matches(...))), $period),
                $types,
            ));
        }

        return new PlayerStatisticsReport(
            period: $period,
            scope: $scope,
            filters: $filters,
            scopeCounts: $scopeCounts,
            totals: $totals,
            previousTotals: $previousTotals,
            comparisonPeriod: $previous,
            activity: $this->activity($scopedPeriod, $period, $today),
            sizes: $this->sizes($scope, $overall, $categories),
            brands: $this->brands($overall, $scopedBefore),
            personalBests: $withHistory === false || $period->kind === StatisticsPeriod::ALL ? [] : $this->personalBests(
                $inPeriod[$scope->timesType()],
                array_values(array_filter(
                    $filtered[$scope->timesType()],
                    static fn (SolvedPuzzle $result): bool => self::dateOf($result) < $period->from,
                )),
            ),
            mix: $this->mix($scopedPeriod),
            records: $this->records($scopedPeriod, $scopedBefore),
            sizeOptions: array_map(
                static fn (int $pieces, int $solves): array => ['pieces' => $pieces, 'solves' => $solves],
                array_keys($sizeOptions),
                array_values($sizeOptions),
            ),
            brandOptions: array_map(
                static fn (string|int $name, int $solves): array => ['name' => (string) $name, 'solves' => $solves],
                array_keys($brandOptions),
                array_values($brandOptions),
            ),
            // The solves the tiles count: never a suspicious result, never an unfinished one
            optionCounts: $optionCounts,
            typesInPeriod: array_map(
                static fn (string $type): string => $type === 'duo' ? 'pair' : $type,
                array_keys($typesInPeriod),
            ),
            resultIdsBeforeOwnFields: array_values(array_unique(array_map(
                static fn (SolvedPuzzle $result): string => $result->timeId,
                array_filter($beforeOwnFields, static fn (SolvedPuzzle $result): bool => $result->suspicious === false && $result->isSolve()),
            ))),
        );
    }

    /**
     * The page's tiles alone (scope All, no filter) for a period and for periods inside it, from one load of the
     * player's results - the apps' "My puzzling" widget (NativeWidgetStats). The same rows and the same counting as
     * build(), so a widget never shows another number than the page.
     *
     * @return non-empty-list<StatisticsTotals> of $period first, then of each $inside in its order
     */
    public function totalsWithin(string $playerId, StatisticsPeriod $period, StatisticsPeriod ...$inside): array
    {
        $groups = $this->getPlayerSolvedPuzzles->groupByPlayerId($playerId, $period->from, $period->to);
        $byType = [
            array_values($this->getPlayerSolvedPuzzles->soloByPlayerId($playerId, $period->from, $period->to)),
            array_values($groups['duo']),
            array_values($groups['team']),
        ];

        $totals = [];

        foreach ([$period, ...array_values($inside)] as $part) {
            $results = array_map(fn (array $ofType): array => $this->within($ofType, $part), $byType);
            $categories = array_map(static fn (array $ofType): PerCategoryStatistics => new PerCategoryStatistics($ofType), $results);
            $totals[] = $this->totals(new OverallStatistics(...$categories), $categories, array_merge(...$results));
        }

        return $totals;
    }

    /**
     * The date the period is read by - the same column the statistics query filters on
     */
    private static function dateOf(SolvedPuzzle $result): DateTimeImmutable
    {
        return $result->finishedAt ?? $result->trackedAt;
    }

    /**
     * @param list<SolvedPuzzle> $results
     * @return list<SolvedPuzzle>
     */
    private function within(array $results, StatisticsPeriod $period): array
    {
        return array_values(array_filter(
            $results,
            static fn (SolvedPuzzle $result): bool => $period->contains(self::dateOf($result)),
        ));
    }

    /**
     * @param list<PerCategoryStatistics> $categories
     * @param list<SolvedPuzzle> $results
     */
    private function totals(OverallStatistics $overall, array $categories, array $results): StatisticsTotals
    {
        $activeDays = [];

        foreach ($categories as $category) {
            foreach ($category->activeDays as $day) {
                $activeDays[$day] = true;
            }
        }

        $puzzles = [];

        foreach ($results as $result) {
            if ($result->suspicious === false && $result->isSolve()) {
                $puzzles[$result->puzzleId] = true;
            }
        }

        return new StatisticsTotals(
            solves: $overall->solvedPuzzle->count,
            relaxSolves: $overall->solvedPuzzle->relaxCount,
            pieces: $overall->totalPieces,
            seconds: $overall->timeSpentSolving->total,
            activeDays: count($activeDays),
            longestStreak: $overall->longestStreak,
            distinctPuzzles: count($puzzles),
        );
    }

    /**
     * One bar per day, month or year of the period, empty ones included. A result counts in a bar only when its date
     * is known that exactly: one known to its month is in the month's bar, never on a day.
     *
     * @param list<SolvedPuzzle> $results
     * @return list<StatisticsActivityBucket>
     */
    private function activity(array $results, StatisticsPeriod $period, DateTimeImmutable $today): array
    {
        $granularity = $period->granularity();
        $end = $period->to < $today ? $period->to : $today;

        $step = match ($granularity) {
            'day' => '+1 day',
            'month' => '+1 month',
            'year' => '+1 year',
        };

        $start = match ($granularity) {
            'day' => $period->from->setTime(0, 0),
            'month' => $period->from->modify('first day of this month')->setTime(0, 0),
            'year' => $period->from->setDate((int) $period->from->format('Y'), 1, 1)->setTime(0, 0),
        };

        /** @var array<string, array{start: DateTimeImmutable, solves: int, seconds: int, pieces: int}> $buckets */
        $buckets = [];

        for ($cursor = $start; $cursor <= $end; $cursor = $cursor->modify($step)) {
            $buckets[StatisticsActivityBucket::keyOf($granularity, $cursor)] = ['start' => $cursor, 'solves' => 0, 'seconds' => 0, 'pieces' => 0];
        }

        foreach ($results as $result) {
            if ($result->suspicious) {
                continue;
            }

            $precision = $result->finishedAt === null ? DatePrecision::Day : $result->datePrecision;
            $fits = match ($granularity) {
                'day' => $precision === DatePrecision::Day,
                'month' => $precision !== DatePrecision::Year,
                'year' => true,
            };

            $key = StatisticsActivityBucket::keyOf($granularity, self::dateOf($result));

            if ($fits === false || !isset($buckets[$key])) {
                continue;
            }

            $buckets[$key]['pieces'] += $result->piecesPlaced ?? $result->piecesCount;

            // The time spent rule of PerCategoryStatistics: an unfinished result its time spent, a solve its time -
            // only on a known day, so the bars add up to the "Time puzzling" total
            $hasDay = $precision === DatePrecision::Day;

            if ($hasDay && $result->time === null && $result->secondsSpent !== null) {
                $buckets[$key]['seconds'] += $result->secondsSpent;
            }

            if ($result->isSolve()) {
                $buckets[$key]['solves']++;

                if ($hasDay && $result->time !== null) {
                    $buckets[$key]['seconds'] += $result->time;
                }
            }
        }

        return array_values(array_map(
            static fn (array $bucket): StatisticsActivityBucket => new StatisticsActivityBucket(
                $granularity,
                $bucket['start'],
                $bucket['solves'],
                $bucket['seconds'],
                $bucket['pieces'],
            ),
            $buckets,
        ));
    }

    /**
     * Every size of the scope with its solves; the times from the scope's times type
     *
     * @param array<'solo'|'duo'|'team', PerCategoryStatistics> $categories
     * @return list<StatisticsSizeRow>
     */
    private function sizes(StatisticsScope $scope, OverallStatistics $overall, array $categories): array
    {
        $timed = [];
        $relax = [];

        foreach ($scope->puzzlingTypes() as $type) {
            foreach ($categories[$type]->perPieces as $pieces) {
                $timed[$pieces->pieces] = ($timed[$pieces->pieces] ?? 0) + $pieces->timedCount;
                $relax[$pieces->pieces] = ($relax[$pieces->pieces] ?? 0) + $pieces->relaxCount;
            }
        }

        $times = [];

        foreach ($categories[$scope->timesType()]->perPieces as $pieces) {
            $times[$pieces->pieces] = $pieces;
        }

        $rows = [];

        foreach ($overall->perPiecesCount as $pieces => $solves) {
            $rows[] = new StatisticsSizeRow(
                pieces: $pieces,
                solves: $solves,
                timedSolves: $timed[$pieces] ?? 0,
                relaxSolves: $relax[$pieces] ?? 0,
                bestTime: isset($times[$pieces]) ? $times[$pieces]->fastestTime : null,
                averageTime: isset($times[$pieces]) ? $times[$pieces]->averageTime : null,
            );
        }

        // Most solved first; a tie by the timed solves, then the bigger size (PerCategoryStatistics' order)
        usort($rows, static fn (StatisticsSizeRow $a, StatisticsSizeRow $b): int => $b->solves <=> $a->solves
            ?: $b->timedSolves <=> $a->timedSolves
            ?: $b->pieces <=> $a->pieces);

        return $rows;
    }

    /**
     * @param list<SolvedPuzzle> $before
     * @return list<StatisticsBrandRow>
     */
    private function brands(OverallStatistics $overall, array $before): array
    {
        $known = [];

        foreach ($before as $result) {
            if ($result->suspicious === false && $result->isSolve()) {
                $known[$result->manufacturerName] = true;
            }
        }

        $rows = [];

        foreach ($overall->solvedPuzzle->countPerManufacturer as $name => $solves) {
            $rows[] = new StatisticsBrandRow((string) $name, $solves, $before !== [] && !isset($known[(string) $name]));
        }

        usort($rows, static fn (StatisticsBrandRow $a, StatisticsBrandRow $b): int => $b->solves <=> $a->solves ?: strcmp($a->name, $b->name));

        return $rows;
    }

    /**
     * The sizes whose fastest time in the period beat every earlier time of the size - the ones that beat an earlier time
     * first, then first timed solves of a size; newest first in each
     *
     * @param list<SolvedPuzzle> $period
     * @param list<SolvedPuzzle> $before
     * @return list<StatisticsPersonalBest>
     */
    private function personalBests(array $period, array $before): array
    {
        $timed = static fn (SolvedPuzzle $result): bool => $result->suspicious === false
            && $result->isSolve()
            && $result->time !== null
            && $result->time > 0;

        $earlierBest = [];

        foreach (array_filter($before, $timed) as $result) {
            assert($result->time !== null);
            $earlierBest[$result->piecesCount] = min($earlierBest[$result->piecesCount] ?? PHP_INT_MAX, $result->time);
        }

        /** @var array<int, SolvedPuzzle> $best */
        $best = [];

        foreach (array_filter($period, $timed) as $result) {
            $current = $best[$result->piecesCount] ?? null;

            if ($current === null || $result->time < $current->time || ($result->time === $current->time && self::dateOf($result) < self::dateOf($current))) {
                $best[$result->piecesCount] = $result;
            }
        }

        $personalBests = [];

        foreach ($best as $pieces => $result) {
            assert($result->time !== null);
            $previous = $earlierBest[$pieces] ?? null;

            if ($previous !== null && $result->time >= $previous) {
                continue;
            }

            $personalBests[] = new StatisticsPersonalBest(
                pieces: $pieces,
                time: $result->time,
                previousBest: $previous,
                timeId: $result->timeId,
                puzzleId: $result->puzzleId,
                puzzleName: $result->puzzleName,
                puzzleImage: $result->puzzleImage,
                solvedAt: self::dateOf($result),
                datePrecision: $result->finishedAt === null ? DatePrecision::Day : $result->datePrecision,
                brandName: $result->manufacturerName,
            );
        }

        usort($personalBests, static fn (StatisticsPersonalBest $a, StatisticsPersonalBest $b): int => ($a->previousBest === null) <=> ($b->previousBest === null)
            ?: $b->solvedAt <=> $a->solvedAt
            ?: $b->pieces <=> $a->pieces);

        return $personalBests;
    }

    /**
     * @param list<SolvedPuzzle> $results
     */
    private function mix(array $results): StatisticsMix
    {
        $solves = array_values(array_filter(
            $results,
            static fn (SolvedPuzzle $result): bool => $result->suspicious === false && $result->isSolve(),
        ));

        $count = static fn (callable $condition): int => count(array_filter($solves, $condition));

        return new StatisticsMix(
            solves: count($solves),
            firstTries: $count(static fn (SolvedPuzzle $result): bool => $result->firstAttempt),
            unboxed: $count(static fn (SolvedPuzzle $result): bool => $result->unboxed),
            atEvents: $count(static fn (SolvedPuzzle $result): bool => $result->competitionId !== null),
            relax: $count(static fn (SolvedPuzzle $result): bool => $result->isRelax()),
            withPhoto: $count(static fn (SolvedPuzzle $result): bool => $result->finishedPuzzlePhoto !== null),
        );
    }

    /**
     * @param list<SolvedPuzzle> $results
     * @param list<SolvedPuzzle> $before
     */
    private function records(array $results, array $before): null|StatisticsRecords
    {
        $solves = array_values(array_filter(
            $results,
            static fn (SolvedPuzzle $result): bool => $result->suspicious === false && $result->isSolve(),
        ));

        // A biggest puzzle, a busiest day and "1 different puzzle" out of one or two solves say nothing
        if (count($solves) < self::RECORDS_FROM_SOLVES) {
            return null;
        }

        $biggest = $solves[0];
        $perDay = [];
        $perPuzzle = [];

        foreach ($solves as $result) {
            if (
                $result->piecesCount > $biggest->piecesCount
                || ($result->piecesCount === $biggest->piecesCount && self::dateOf($result) < self::dateOf($biggest))
            ) {
                $biggest = $result;
            }

            $perPuzzle[$result->puzzleId] ??= ['name' => $result->puzzleName, 'image' => $result->puzzleImage, 'pieces' => $result->piecesCount, 'brand' => $result->manufacturerName, 'solves' => 0];
            $perPuzzle[$result->puzzleId]['solves']++;

            if ($result->finishedAt === null || $result->datePrecision === DatePrecision::Day) {
                $day = self::dateOf($result)->format('Y-m-d');
                $perDay[$day] ??= ['solves' => 0, 'seconds' => 0];
                $perDay[$day]['solves']++;
                $perDay[$day]['seconds'] += $result->time ?? 0;
            }
        }

        $busiestDay = null;
        $busiest = ['solves' => 0, 'seconds' => 0];

        foreach ($perDay as $day => $values) {
            if (
                $values['solves'] > $busiest['solves']
                || ($values['solves'] === $busiest['solves'] && $values['seconds'] > $busiest['seconds'])
            ) {
                $busiestDay = (string) $day;
                $busiest = $values;
            }
        }

        $mostSolvedId = null;
        $mostSolved = ['name' => null, 'image' => null, 'pieces' => 0, 'brand' => null, 'solves' => 0];

        foreach ($perPuzzle as $puzzleId => $values) {
            if ($values['solves'] > $mostSolved['solves']) {
                $mostSolvedId = (string) $puzzleId;
                $mostSolved = $values;
            }
        }

        $solvedBefore = [];

        foreach ($before as $result) {
            if ($result->suspicious === false && $result->isSolve()) {
                $solvedBefore[$result->puzzleId] = true;
            }
        }

        $hasMostSolved = $mostSolved['solves'] >= 2;

        return new StatisticsRecords(
            biggestPieces: $biggest->piecesCount,
            biggestTime: $biggest->time,
            biggestSolvedAt: self::dateOf($biggest),
            biggestDatePrecision: $biggest->finishedAt === null ? DatePrecision::Day : $biggest->datePrecision,
            busiestDay: $busiestDay !== null ? new DateTimeImmutable($busiestDay) : null,
            busiestDaySolves: $busiest['solves'],
            busiestDaySeconds: $busiest['seconds'],
            mostSolvedPuzzleId: $hasMostSolved ? $mostSolvedId : null,
            mostSolvedPuzzleName: $hasMostSolved ? $mostSolved['name'] : null,
            mostSolvedPuzzleImage: $hasMostSolved ? $mostSolved['image'] : null,
            mostSolvedPieces: $mostSolved['pieces'],
            mostSolvedBrandName: $mostSolved['brand'],
            mostSolvedCount: $hasMostSolved ? $mostSolved['solves'] : 0,
            distinctPuzzles: count($perPuzzle),
            solvedAgain: count(array_intersect_key($perPuzzle, $solvedBefore)),
        );
    }
}
