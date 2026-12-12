<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Statistics;

use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Services\ComputeStatistics;
use SpeedPuzzling\Web\Services\Statistics\PlayerStatisticsReportBuilder;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\Statistics\StatisticsFilters;
use SpeedPuzzling\Web\Value\Statistics\StatisticsPeriod;
use SpeedPuzzling\Web\Value\Statistics\StatisticsScope;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class PlayerStatisticsReportBuilderTest extends KernelTestCase
{
    /**
     * The page counts by the old page's rule (PerCategoryStatistics), never a copy of it
     */
    public function testTotalsMatchTheCountingRule(): void
    {
        $period = $this->allTime(PlayerFixture::PLAYER_REGULAR);
        $report = $this->builder()->build(PlayerFixture::PLAYER_REGULAR, $period, StatisticsScope::All, StatisticsFilters::none(), withHistory: true);

        [$overall, $solo, $duo, $team] = self::getContainer()->get(ComputeStatistics::class)->forPlayer(
            playerId: PlayerFixture::PLAYER_REGULAR,
            dateFrom: $period->from,
            dateTo: $period->to,
            onlyFirstTries: false,
        );

        self::assertGreaterThan(0, $report->totals->solves);
        self::assertSame($overall->solvedPuzzle->count, $report->totals->solves);
        self::assertSame($overall->totalPieces, $report->totals->pieces);
        self::assertSame($overall->timeSpentSolving->total, $report->totals->seconds);
        self::assertSame($overall->longestStreak, $report->totals->longestStreak);
        self::assertSame(
            ['all' => $overall->solvedPuzzle->count, 'solo' => $solo->solvedPuzzle->count, 'pair' => $duo->solvedPuzzle->count, 'team' => $team->solvedPuzzle->count],
            $report->scopeCounts,
        );

        // Every size's solves add up to the solves, every brand's too
        self::assertSame($report->totals->solves, array_sum(array_map(static fn ($row): int => $row->solves, $report->sizes)));
        self::assertSame($report->totals->solves, array_sum(array_map(static fn ($row): int => $row->solves, $report->brands)));

        // The chart's bars add up to the totals (all results here are known to the day)
        self::assertSame($report->totals->solves, array_sum(array_map(static fn ($bucket): int => $bucket->solves, $report->activity)));
        self::assertSame($report->totals->seconds, array_sum(array_map(static fn ($bucket): int => $bucket->seconds, $report->activity)));
    }

    public function testScopeAndFiltersNarrowEveryNumber(): void
    {
        $period = $this->allTime(PlayerFixture::PLAYER_REGULAR);
        $builder = $this->builder();

        $all = $builder->build(PlayerFixture::PLAYER_REGULAR, $period, StatisticsScope::All, StatisticsFilters::none(), withHistory: true);
        $solo = $builder->build(PlayerFixture::PLAYER_REGULAR, $period, StatisticsScope::Solo, StatisticsFilters::none(), withHistory: true);
        $firstTries = $builder->build(PlayerFixture::PLAYER_REGULAR, $period, StatisticsScope::All, new StatisticsFilters(onlyFirstTries: true), withHistory: true);

        self::assertSame($all->scopeCounts['solo'], $solo->totals->solves);
        self::assertSame($firstTries->mix->solves, $firstTries->mix->firstTries);
        self::assertLessThanOrEqual($all->totals->solves, $firstTries->totals->solves);

        // The filter sheet offers what the period has, before any filter
        self::assertSame($all->sizeOptions, $firstTries->sizeOptions);
    }

    public function testPersonalBestsBeatEveryEarlierTimeOfTheirSize(): void
    {
        $solvedPuzzles = self::getContainer()->get(GetPlayerSolvedPuzzles::class);
        $now = TestClock::now();
        $period = StatisticsPeriod::year((int) $now->format('Y'));
        $report = $this->builder()->build(PlayerFixture::PLAYER_REGULAR, $period, StatisticsScope::Solo, StatisticsFilters::none(), withHistory: true);

        $earlier = $solvedPuzzles->soloByPlayerId(PlayerFixture::PLAYER_REGULAR, null, $period->from->modify('-1 second'));

        foreach ($report->personalBests as $best) {
            foreach ($earlier as $result) {
                if ($result->piecesCount === $best->pieces && $result->time !== null && $result->suspicious === false && $result->isSolve()) {
                    self::assertLessThan($result->time, $best->time);
                }
            }

            self::assertTrue($period->contains($best->solvedAt));
        }

        // The ones that beat an earlier time come first, the first timed solves of a size after them
        $kinds = array_map(static fn ($best): bool => $best->previousBest === null, $report->personalBests);
        $sorted = $kinds;
        sort($sorted);
        self::assertSame($sorted, $kinds);
    }

    public function testARunningYearIsComparedWithTheSameDaysOfTheYearBefore(): void
    {
        $now = TestClock::now();
        $period = StatisticsPeriod::year((int) $now->format('Y'));
        $report = $this->builder()->build(PlayerFixture::PLAYER_REGULAR, $period, StatisticsScope::All, StatisticsFilters::none(), withHistory: true);

        $comparison = $report->comparisonPeriod;
        self::assertNotNull($comparison);
        self::assertTrue($comparison->isCut());
        self::assertSame(((int) $now->format('Y') - 1) . $now->format('-m-d'), $comparison->to->format('Y-m-d'));

        // A finished year: all of the year before
        $finished = $this->builder()->build(PlayerFixture::PLAYER_REGULAR, StatisticsPeriod::year((int) $now->format('Y') - 1), StatisticsScope::All, StatisticsFilters::none(), withHistory: true);
        self::assertNotNull($finished->comparisonPeriod);
        self::assertFalse($finished->comparisonPeriod->isCut());
    }

    public function testFreeViewersReportReadsNoHistory(): void
    {
        $now = TestClock::now();
        $period = StatisticsPeriod::month((int) $now->format('Y'), (int) $now->format('n'));
        $report = $this->builder()->build(PlayerFixture::PLAYER_REGULAR, $period, StatisticsScope::All, StatisticsFilters::none(), withHistory: false);

        self::assertNull($report->previousTotals);
        self::assertSame([], $report->personalBests);
        self::assertSame(0, $report->newBrandsCount());
    }

    public function testPeriods(): void
    {
        $month = StatisticsPeriod::month(2026, 3);
        self::assertSame('2026-02-01', $month->previous()?->from->format('Y-m-d'));
        self::assertSame('day', $month->granularity());
        self::assertSame(31, $month->days());

        $year = StatisticsPeriod::year(2025);
        self::assertSame('2024-01-01', $year->previous()?->from->format('Y-m-d'));
        self::assertSame('month', $year->granularity());

        $range = StatisticsPeriod::range(new \DateTimeImmutable('2026-03-10'), new \DateTimeImmutable('2026-03-19'));
        self::assertSame(10, $range->days());
        $before = $range->previous();
        self::assertNotNull($before);
        self::assertSame('2026-02-28', $before->from->format('Y-m-d'));
        self::assertSame('2026-03-09', $before->to->format('Y-m-d'));

        // A running month or year is compared with the same days of the one before, a finished one with all of it
        $running = StatisticsPeriod::month(2026, 12)->comparison(new \DateTimeImmutable('2026-12-12 10:00'));
        self::assertNotNull($running);
        self::assertSame('2026-11-01', $running->from->format('Y-m-d'));
        self::assertSame('2026-11-12', $running->to->format('Y-m-d'));
        self::assertTrue($running->isCut());

        $finished = StatisticsPeriod::month(2026, 11)->comparison(new \DateTimeImmutable('2026-12-12 10:00'));
        self::assertNotNull($finished);
        self::assertSame('2026-10-31', $finished->to->format('Y-m-d'));
        self::assertFalse($finished->isCut());

        // 31 March against February: the whole of February, never days of March
        $endOfMarch = StatisticsPeriod::month(2026, 3)->comparison(new \DateTimeImmutable('2026-03-31 08:00'));
        self::assertNotNull($endOfMarch);
        self::assertSame('2026-02-28', $endOfMarch->to->format('Y-m-d'));
        self::assertFalse($endOfMarch->isCut());

        $runningYear = StatisticsPeriod::year(2026)->comparison(new \DateTimeImmutable('2026-12-12 10:00'));
        self::assertNotNull($runningYear);
        self::assertSame('2025-01-01', $runningYear->from->format('Y-m-d'));
        self::assertSame('2025-12-12', $runningYear->to->format('Y-m-d'));
        self::assertTrue($runningYear->isCut());

        $long = StatisticsPeriod::allTime(new \DateTimeImmutable('2019-05-01'), new \DateTimeImmutable('2026-03-01'));
        self::assertSame('year', $long->granularity());
        self::assertNull($long->previous());
    }

    public function testFiltersFromQueryDropAnythingUnknown(): void
    {
        $filters = StatisticsFilters::fromQuery(['1000', 'x', '-5', '500', '1000'], ['Ravensburger', '', ['nested']], '1', 'yes', 'moon', 'relax');

        self::assertSame([500, 1000], $filters->pieces);
        self::assertSame(['Ravensburger'], $filters->brands);
        self::assertTrue($filters->onlyFirstTries);
        self::assertFalse($filters->onlyUnboxed);
        self::assertNull($filters->where);
        self::assertSame('relax', $filters->timing);
        self::assertSame(4, $filters->activeCount());
    }

    private function builder(): PlayerStatisticsReportBuilder
    {
        return self::getContainer()->get(PlayerStatisticsReportBuilder::class);
    }

    private function allTime(string $playerId): StatisticsPeriod
    {
        $first = self::getContainer()->get(GetPlayerSolvedPuzzles::class)->getOldestResultDate($playerId);
        self::assertNotNull($first);

        return StatisticsPeriod::allTime($first, TestClock::now());
    }
}
