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
     */
    public function __construct(
        public StatisticsPeriod $period,
        public StatisticsScope $scope,
        public StatisticsFilters $filters,
        public array $scopeCounts,
        public StatisticsTotals $totals,
        public null|StatisticsTotals $previousTotals,
        public array $activity,
        public array $sizes,
        public array $brands,
        public array $personalBests,
        public StatisticsMix $mix,
        public null|StatisticsRecords $records,
        public array $sizeOptions,
        public array $brandOptions,
    ) {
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
