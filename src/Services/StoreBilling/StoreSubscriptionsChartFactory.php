<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling;

use DateInterval;
use DatePeriod;
use DateTimeImmutable;
use Symfony\UX\Chartjs\Builder\ChartBuilderInterface;
use Symfony\UX\Chartjs\Model\Chart;

/**
 * The chart of /admin/store-subscriptions: new store subscriptions per UTC day as bars stacked by plan (yearly strong,
 * monthly light - the same colours as the plan pill of the rows below), and the running total of all of them as a line
 * on its own axis.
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
     * @param array{before: int, days: list<array{day: string, monthly: int, yearly: int, other: int}>} $newPerDay
     */
    public function newPerDay(array $newPerDay, DateTimeImmutable $from, DateTimeImmutable $to): Chart
    {
        $byDay = array_column($newPerDay['days'], null, 'day');
        $days = [];

        foreach (new DatePeriod($from, new DateInterval('P1D'), $to, DatePeriod::INCLUDE_END_DATE) as $day) {
            $days[] = $day->format('Y-m-d');
        }

        $series = static fn (string $plan): array => array_map(static fn (string $day): int => $byDay[$day][$plan] ?? 0, $days);
        $total = $newPerDay['before'];
        $cumulative = [];

        foreach ($days as $day) {
            $total += ($byDay[$day]['monthly'] ?? 0) + ($byDay[$day]['yearly'] ?? 0) + ($byDay[$day]['other'] ?? 0);
            $cumulative[] = $total;
        }

        $bar = static fn (string $label, array $data, string $color): array => [
            'type' => 'bar',
            'label' => $label,
            'data' => $data,
            'backgroundColor' => $color,
            'stack' => 'new',
            'yAxisID' => 'y',
            'order' => 2,
        ];

        $datasets = [
            [
                'type' => 'line',
                'label' => 'All so far',
                'data' => $cumulative,
                'borderColor' => self::TOTAL_COLOR,
                'backgroundColor' => self::TOTAL_COLOR,
                'borderWidth' => 2,
                'pointRadius' => 0,
                'pointHitRadius' => 12,
                'tension' => 0,
                'yAxisID' => 'y1',
                'order' => 1,
            ],
            $bar('New yearly', $series('yearly'), self::YEARLY_COLOR),
            $bar('New monthly', $series('monthly'), self::MONTHLY_COLOR),
        ];

        if (array_sum($series('other')) > 0) {
            $datasets[] = $bar('New, other product', $series('other'), self::OTHER_COLOR);
        }

        $chart = $this->chartBuilder->createChart(Chart::TYPE_BAR);

        $chart->setData([
            'labels' => array_map(static fn (string $day): string => (new DateTimeImmutable($day))->format('j. n.'), $days),
            'datasets' => $datasets,
        ]);

        $chart->setOptions([
            'responsive' => true,
            'maintainAspectRatio' => false,
            'interaction' => ['mode' => 'index', 'intersect' => false],
            'scales' => [
                'x' => ['stacked' => true, 'grid' => ['display' => false], 'ticks' => ['maxTicksLimit' => 12, 'maxRotation' => 0]],
                'y' => ['stacked' => true, 'beginAtZero' => true, 'ticks' => ['precision' => 0], 'title' => ['display' => true, 'text' => 'New per day']],
                'y1' => ['position' => 'right', 'beginAtZero' => true, 'grid' => ['drawOnChartArea' => false], 'ticks' => ['precision' => 0], 'title' => ['display' => true, 'text' => 'All so far']],
            ],
            'plugins' => [
                'legend' => ['position' => 'bottom'],
            ],
        ]);

        return $chart;
    }
}
