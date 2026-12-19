<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling;

use DateInterval;
use DatePeriod;
use DateTimeImmutable;
use Symfony\UX\Chartjs\Builder\ChartBuilderInterface;
use Symfony\UX\Chartjs\Model\Chart;

/**
 * The charts of /admin/store-subscriptions: new store subscriptions per UTC day as bars stacked by plan (yearly strong,
 * monthly light - the same colours as the plan pill of the rows below), and the running total of all of them as a chart
 * of its own (one measure per chart: a second axis in one chart misleads).
 */
final readonly class StoreSubscriptionsChartFactory
{
    /** Shared with templates/admin/store_subscriptions/_plan_badge.html.twig */
    public const string MONTHLY_COLOR = '#8fb8f0';
    public const string YEARLY_COLOR = '#6f42c1';
    private const string OTHER_COLOR = '#adb5bd';
    private const string TOTAL_COLOR = '#f0a33a';

    public function __construct(
        private ChartBuilderInterface $chartBuilder,
    ) {
    }

    /**
     * New purchases per day as bars stacked by plan - one measure, one axis
     *
     * @param array{before: int, days: list<array{day: string, monthly: int, yearly: int, other: int}>} $newPerDay
     */
    public function newPerDay(array $newPerDay, DateTimeImmutable $from, DateTimeImmutable $to): Chart
    {
        $byDay = array_column($newPerDay['days'], null, 'day');
        $days = self::days($from, $to);
        $series = static fn (string $plan): array => array_map(static fn (string $day): int => $byDay[$day][$plan] ?? 0, $days);

        $bar = static fn (string $label, array $data, string $color): array => [
            'label' => $label,
            'data' => $data,
            'backgroundColor' => $color,
            'borderRadius' => 2,
        ];

        $datasets = [
            $bar('Yearly', $series('yearly'), self::YEARLY_COLOR),
            $bar('Monthly', $series('monthly'), self::MONTHLY_COLOR),
        ];

        if (array_sum($series('other')) > 0) {
            $datasets[] = $bar('Other product', $series('other'), self::OTHER_COLOR);
        }

        return $this->chart(Chart::TYPE_BAR, $days, $datasets, stacked: true, legend: true);
    }

    /**
     * The running total of all purchases on its own chart (the days before the period included)
     *
     * @param array{before: int, days: list<array{day: string, monthly: int, yearly: int, other: int}>} $newPerDay
     */
    public function totalSoFar(array $newPerDay, DateTimeImmutable $from, DateTimeImmutable $to): Chart
    {
        $byDay = array_column($newPerDay['days'], null, 'day');
        $total = $newPerDay['before'];
        $cumulative = [];
        $days = self::days($from, $to);

        foreach ($days as $day) {
            $total += ($byDay[$day]['monthly'] ?? 0) + ($byDay[$day]['yearly'] ?? 0) + ($byDay[$day]['other'] ?? 0);
            $cumulative[] = $total;
        }

        return $this->chart(Chart::TYPE_LINE, $days, [[
            'label' => 'All purchases so far',
            'data' => $cumulative,
            'borderColor' => self::TOTAL_COLOR,
            'backgroundColor' => self::TOTAL_COLOR,
            'borderWidth' => 2,
            'pointRadius' => 0,
            'pointHitRadius' => 12,
            'tension' => 0,
        ]], stacked: false, legend: false);
    }

    /**
     * @return list<string> Y-m-d
     */
    private static function days(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $days = [];

        foreach (new DatePeriod($from, new DateInterval('P1D'), $to, DatePeriod::INCLUDE_END_DATE) as $day) {
            $days[] = $day->format('Y-m-d');
        }

        return $days;
    }

    /**
     * @param list<string> $days
     * @param list<array<string, mixed>> $datasets
     */
    private function chart(string $type, array $days, array $datasets, bool $stacked, bool $legend): Chart
    {
        $chart = $this->chartBuilder->createChart($type);

        $chart->setData([
            'labels' => array_map(static fn (string $day): string => (new DateTimeImmutable($day))->format('j. n.'), $days),
            'datasets' => $datasets,
        ]);

        $chart->setOptions([
            'responsive' => true,
            'maintainAspectRatio' => false,
            'interaction' => ['mode' => 'index', 'intersect' => false],
            'scales' => [
                'x' => ['stacked' => $stacked, 'grid' => ['display' => false], 'ticks' => ['maxTicksLimit' => 12, 'maxRotation' => 0]],
                'y' => ['stacked' => $stacked, 'beginAtZero' => true, 'ticks' => ['precision' => 0]],
            ],
            'plugins' => [
                'legend' => ['display' => $legend, 'position' => 'bottom'],
            ],
        ]);

        return $chart;
    }
}
