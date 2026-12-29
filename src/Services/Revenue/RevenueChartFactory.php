<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Revenue;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\Revenue\RevenueMonth;
use SpeedPuzzling\Web\Value\ChartColour;
use Symfony\UX\Chartjs\Builder\ChartBuilderInterface;
use Symfony\UX\Chartjs\Model\Chart;

/**
 * The charts of /admin/revenue (docs/features/revenue.md "Dashboard"). One measure per chart, never a second axis.
 * Platform colours follow the platform on every chart (checked for colour-blind separation in this stack order:
 * vouchers, web, iOS, Android); a single total is slate, never a platform's colour. The parts of the revenue have the
 * colours of the bars above them on the page.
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
    private const string MONEY_BACK_COLOR = '#a8393b';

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
     * @param list<RevenueMonth> $months
     */
    public function mrr(array $months): Chart
    {
        return $this->line($months, 'MRR', array_map(static fn (RevenueMonth $month): int => $month->mrr, $months), money: true);
    }

    /**
     * @param list<RevenueMonth> $months
     */
    public function activeSubscribers(array $months): Chart
    {
        return $this->line($months, 'Paying subscribers', array_map(static fn (RevenueMonth $month): int => $month->paying, $months), money: false);
    }

    /**
     * New subscriptions up, ended ones down - like Stripe's "Active subscribers growth"
     *
     * @param list<RevenueMonth> $months
     */
    public function growth(array $months): Chart
    {
        return $this->chart(Chart::TYPE_BAR, self::monthLabels($months), [
            self::bar('New', array_map(static fn (RevenueMonth $month): int => $month->new, $months), ChartColour::Other->value),
            self::bar('Ended', array_map(static fn (RevenueMonth $month): int => -$month->ended, $months), self::ENDED_COLOR),
        ], stacked: true, money: false);
    }

    /**
     * The parts stacked, money back and Stripe's own invoices below the line
     *
     * @param list<RevenueMonth> $months
     */
    public function revenuePerMonth(array $months): Chart
    {
        return $this->chart(Chart::TYPE_BAR, self::monthLabels($months), [
            self::bar('Renewals', array_map(static fn (RevenueMonth $month): int => $month->revenue->renewals, $months), ChartColour::Ink->value),
            self::bar('New', array_map(static fn (RevenueMonth $month): int => $month->revenue->new, $months), ChartColour::Other->value),
            self::bar('One time', array_map(static fn (RevenueMonth $month): int => $month->revenue->once, $months), ChartColour::Rest->value),
            self::bar('Money back and Stripe\'s invoices', array_map(static fn (RevenueMonth $month): int => $month->revenue->moneyBack + $month->revenue->ownFees, $months), self::MONEY_BACK_COLOR),
        ], stacked: true, money: true);
    }

    /**
     * @param list<RevenueMonth> $months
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
        return array_map(static fn (string $day): string => (new DateTimeImmutable($day))->format('j M'), array_keys($days));
    }

    /**
     * @param list<RevenueMonth> $months
     * @return list<string>
     */
    private static function monthLabels(array $months): array
    {
        return array_map(static fn (RevenueMonth $month): string => $month->month->format('M Y'), $months);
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
