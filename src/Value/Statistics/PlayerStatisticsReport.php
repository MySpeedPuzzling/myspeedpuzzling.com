<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Statistics;

/**
 * Everything the statistics page shows for one player, period, scope and filters (PlayerStatisticsReportBuilder,
 * docs/features/player-statistics.md). Which parts a viewer sees is the template's business - free viewers get the
 * totals, the top three sizes and brands and the counts in the lock lines.
 */
readonly final class PlayerStatisticsReport
{
    /**
     * @param array{all: int, solo: int, pair: int, team: int} $scopeCounts
     * @param list<StatisticsActivityBucket> $activity
     * @param list<StatisticsSizeRow> $sizes
     * @param list<StatisticsBrandRow> $brands
     * @param list<StatisticsPersonalBest> $personalBests
     * @param list<array{pieces: int, solves: int}> $sizeOptions
     * @param list<array{name: string, solves: int}> $brandOptions
     * @param array{first_tries: int, unboxed: int, events: int, home: int, timed: int, relax: int} $optionCounts the
     *        filter sheet's one-of and yes/no chips counted like $sizeOptions: the period, every scope, before any filter
     * @param list<'solo'|'pair'|'team'> $typesInPeriod the puzzling types the period has before any filter (scope chips)
     * @param list<string> $resultIdsBeforeOwnFields the period's results in scope with every filter but the owner's own
     *                                               fields' - what their counts per value count over
     */
    public function __construct(
        public StatisticsPeriod $period,
        public StatisticsScope $scope,
        public StatisticsFilters $filters,
        public array $scopeCounts,
        public StatisticsTotals $totals,
        public null|StatisticsTotals $previousTotals,
        public null|StatisticsPeriod $comparisonPeriod,
        public array $activity,
        public array $sizes,
        public array $brands,
        public array $personalBests,
        public StatisticsMix $mix,
        public null|StatisticsRecords $records,
        public array $sizeOptions,
        public array $brandOptions,
        public array $optionCounts = ['first_tries' => 0, 'unboxed' => 0, 'events' => 0, 'home' => 0, 'timed' => 0, 'relax' => 0],
        public array $typesInPeriod = [],
        public array $resultIdsBeforeOwnFields = [],
    ) {
    }

    /**
     * Personal bests that beat an earlier time of their size (the builder lists them first)
     *
     * @return list<StatisticsPersonalBest>
     */
    public function improvedBests(): array
    {
        return array_values(array_filter($this->personalBests, static fn (StatisticsPersonalBest $best): bool => $best->previousBest !== null));
    }

    /**
     * Personal bests that are the first timed solve of their size
     *
     * @return list<StatisticsPersonalBest>
     */
    public function firstTimedBests(): array
    {
        return array_values(array_filter($this->personalBests, static fn (StatisticsPersonalBest $best): bool => $best->previousBest === null));
    }

    public function newBrandsCount(): int
    {
        return count(array_filter($this->brands, static fn (StatisticsBrandRow $brand): bool => $brand->isNew));
    }

    public function maxSizeSolves(): int
    {
        return $this->sizes === [] ? 0 : max(array_map(static fn (StatisticsSizeRow $row): int => $row->solves, $this->sizes));
    }

    public function maxBrandSolves(): int
    {
        return $this->brands === [] ? 0 : max(array_map(static fn (StatisticsBrandRow $row): int => $row->solves, $this->brands));
    }

    /**
     * Whether the sizes list shows times of solo results while the page counts everything (StatisticsScope::timesType())
     */
    public function timesAreSoloOnly(): bool
    {
        return $this->scope === StatisticsScope::All;
    }
}
