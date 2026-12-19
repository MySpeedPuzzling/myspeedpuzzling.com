<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Revenue;

use DateTimeImmutable;
use Symfony\UX\Chartjs\Builder\ChartBuilderInterface;
use Symfony\UX\Chartjs\Model\Chart;

/**
 * The charts of /admin/revenue (docs/features/revenue.md "Dashboard"). One measure per chart, never a second axis.
 * Platform colours follow the platform on every chart and card (checked for colour-blind separation in this stack
 * order: vouchers, web, iOS, Android); a single total is slate, never a platform's colour.
 */
final readonly class RevenueChartFactory
{
    public const array COLORS = [
        'vouchers' => '#d6589a',
        'web' => '#e8912a',
        'ios' => '#4e54c8',
        'android' => '#3aa76d',
    ];
    public const array LABELS = [
        'vouchers' => 'Gift vouchers',
        'web' => 'Web',
        'ios' => 'iOS',
        'android' => 'Android',
    ];
    private const string TOTAL_COLOR = '#334155';
    private const string ENDED_COLOR = '#adb5bd';

    public function __construct(
        private ChartBuilderInterface $chartBuilder,
    ) {
    }

    /**
     * @param array<string, array{web: int, ios: int, android: int, web_czk: int, ios_czk: int, android_czk: int, vouchers_czk: int}> $days
     */
    public function newPerDay(array $days): Chart
    {
        $datasets = [];

        foreach (['web', 'ios', 'android'] as $platform) {
            $datasets[] = self::bar(self::LABELS[$platform], array_values(array_map(static fn (array $day): int => $day[$platform], $days)), self::COLORS[$platform]);
        }

        return $this->chart(Chart::TYPE_BAR, self::dayLabels($days), $datasets, stacked: true, money: false);
    }

    /**
     * @param array<string, array{web: int, ios: int, android: int, web_czk: int, ios_czk: int, android_czk: int, vouchers_czk: int}> $days
     */
    public function revenuePerDay(array $days): Chart
    {
        $datasets = [
            self::bar(self::LABELS['vouchers'], array_values(array_map(static fn (array $day): float => $day['vouchers_czk'] / 100, $days)), self::COLORS['vouchers']),
        ];

        foreach (['web', 'ios', 'android'] as $platform) {
            $datasets[] = self::bar(self::LABELS[$platform], array_values(array_map(static fn (array $day): float => $day[$platform . '_czk'] / 100, $days)), self::COLORS[$platform]);
        }

        return $this->chart(Chart::TYPE_BAR, self::dayLabels($days), $datasets, stacked: true, money: true);
    }

    /**
     * @param list<array{month: string, mrr_czk: int, active: int, new: int, ended: int, revenue_czk: int}> $months
     */
    public function mrr(array $months): Chart
    {
        return $this->line($months, 'MRR', array_map(static fn (array $month): float => round($month['mrr_czk'] / 100), $months), money: true);
    }

    /**
     * @param list<array{month: string, mrr_czk: int, active: int, new: int, ended: int, revenue_czk: int}> $months
     */
    public function activeSubscribers(array $months): Chart
    {
        return $this->line($months, 'Paying subscribers', array_map(static fn (array $month): int => $month['active'], $months), money: false);
    }

    /**
     * New subscriptions up, ended ones down - like Stripe's "Active subscribers growth"
     *
     * @param list<array{month: string, mrr_czk: int, active: int, new: int, ended: int, revenue_czk: int}> $months
     */
    public function growth(array $months): Chart
    {
        return $this->chart(Chart::TYPE_BAR, self::monthLabels($months), [
            self::bar('New', array_map(static fn (array $month): int => $month['new'], $months), self::TOTAL_COLOR),
            self::bar('Ended', array_map(static fn (array $month): int => -$month['ended'], $months), self::ENDED_COLOR),
        ], stacked: true, money: false);
    }

    /**
     * @param list<array{month: string, mrr_czk: int, active: int, new: int, ended: int, revenue_czk: int}> $months
     */
    public function revenuePerMonth(array $months): Chart
    {
        return $this->chart(Chart::TYPE_BAR, self::monthLabels($months), [
            self::bar('Revenue', array_map(static fn (array $month): float => round($month['revenue_czk'] / 100), $months), self::TOTAL_COLOR),
        ], stacked: false, money: true);
    }

    /**
     * @param list<array{month: string, mrr_czk: int, active: int, new: int, ended: int, revenue_czk: int}> $months
     * @param list<int|float> $values
     */
    private function line(array $months, string $label, array $values, bool $money): Chart
    {
        return $this->chart(Chart::TYPE_LINE, self::monthLabels($months), [[
            'label' => $label,
            'data' => $values,
            'borderColor' => self::TOTAL_COLOR,
            'backgroundColor' => self::TOTAL_COLOR,
            'borderWidth' => 2,
            'pointRadius' => 0,
            'pointHitRadius' => 12,
            'tension' => 0,
        ]], stacked: false, money: $money);
    }

    /**
     * @param list<int|float> $data
     * @return array<string, mixed>
     */
    private static function bar(string $label, array $data, string $color): array
    {
        return [
            'label' => $label,
            'data' => $data,
            'backgroundColor' => $color,
            'borderColor' => '#ffffff',
            'borderWidth' => 1,
            'borderRadius' => 2,
            'maxBarThickness' => 28,
        ];
    }

    /**
     * @param array<string, mixed> $days
     * @return list<string>
     */
    private static function dayLabels(array $days): array
    {
        return array_map(static fn (string $day): string => (new DateTimeImmutable($day))->format('j. n.'), array_keys($days));
    }

    /**
     * @param list<array{month: string, mrr_czk: int, active: int, new: int, ended: int, revenue_czk: int}> $months
     * @return list<string>
     */
    private static function monthLabels(array $months): array
    {
        return array_map(static fn (array $month): string => (new DateTimeImmutable($month['month'] . '-01'))->format('M Y'), $months);
    }

    /**
     * @param list<string> $labels
     * @param list<array<string, mixed>> $datasets
     */
    private function chart(string $type, array $labels, array $datasets, bool $stacked, bool $money): Chart
    {
        $chart = $this->chartBuilder->createChart($type);
        $chart->setData(['labels' => $labels, 'datasets' => $datasets]);

        $chart->setOptions([
            'responsive' => true,
            'maintainAspectRatio' => false,
            'interaction' => ['mode' => 'index', 'intersect' => false],
            'scales' => [
                'x' => ['stacked' => $stacked, 'grid' => ['display' => false], 'ticks' => ['maxTicksLimit' => 12, 'maxRotation' => 0]],
                'y' => ['stacked' => $stacked, 'beginAtZero' => true, 'grid' => ['color' => '#eef0f3'], 'ticks' => ['precision' => 0], 'title' => ['display' => $money, 'text' => 'CZK']],
            ],
            'plugins' => [
                'legend' => ['display' => count($datasets) > 1, 'position' => 'bottom', 'labels' => ['boxWidth' => 10, 'boxHeight' => 10]],
            ],
        ]);

        return $chart;
    }
}
