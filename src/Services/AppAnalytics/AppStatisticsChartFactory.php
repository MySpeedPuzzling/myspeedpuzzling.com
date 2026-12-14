<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\AppAnalytics;

use DateInterval;
use DatePeriod;
use DateTimeImmutable;
use SpeedPuzzling\Web\Value\AppUserType;
use SpeedPuzzling\Web\Value\ClientDevice;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Chartjs\Builder\ChartBuilderInterface;
use Symfony\UX\Chartjs\Model\Chart;

/**
 * The daily charts of /admin/apps. A colour belongs to a device or a user type, whatever else is in the chart; the same
 * numbers are in the tables beside them.
 */
final readonly class AppStatisticsChartFactory
{
    private const string UNKNOWN = 'unknown';
    private const string UNKNOWN_COLOR = '#c3c8d1';

    private const array DEVICE_COLORS = [
        ClientDevice::IosApp->value => '#4e54c8',
        ClientDevice::AndroidApp->value => '#3aa76d',
        ClientDevice::WebIos->value => '#f0a33a',
        ClientDevice::WebAndroid->value => '#2b9bd3',
        ClientDevice::WebComputer->value => '#8a5cd0',
    ];

    private const array TYPE_COLORS = [
        AppUserType::NewPlayer->value => '#4e54c8',
        AppUserType::Free->value => '#3aa76d',
        AppUserType::Trial->value => '#f0a33a',
        AppUserType::Paid->value => '#2b9bd3',
        AppUserType::Granted->value => '#8a5cd0',
    ];

    public function __construct(
        private ChartBuilderInterface $chartBuilder,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param list<array{day: string, platform: string, type: string, players: int}> $rows
     */
    public function newAppPlayers(array $rows, DateTimeImmutable $from, DateTimeImmutable $to): Chart
    {
        return $this->stacked(
            array_map(static fn (array $row): array => [$row['day'], $row['type'], $row['players']], $rows),
            self::TYPE_COLORS,
            'admin.apps.type.',
            $from,
            $to,
        );
    }

    /**
     * People per device: sign-ups, installs.
     *
     * @param list<array{day: string, device: string, players: int}> $rows
     */
    public function byDevice(array $rows, DateTimeImmutable $from, DateTimeImmutable $to): Chart
    {
        return $this->stacked(
            array_map(static fn (array $row): array => [$row['day'], $row['device'], $row['players']], $rows),
            self::DEVICE_COLORS,
            'admin.apps.device.',
            $from,
            $to,
        );
    }

    /**
     * Lines, not stacks: somebody active on the web and in an app is in both.
     *
     * @param list<array{day: string, ios_app: int, android_app: int, web_phone: int, web_computer: int, web: int}> $rows
     */
    public function active(array $rows, DateTimeImmutable $from, DateTimeImmutable $to): Chart
    {
        $byDay = array_column($rows, null, 'day');
        $days = self::days($from, $to);
        $datasets = [];

        foreach (['web' => '#f0a33a', 'ios_app' => self::DEVICE_COLORS['ios_app'], 'android_app' => self::DEVICE_COLORS['android_app']] as $column => $color) {
            $datasets[] = [
                'label' => $this->translator->trans('admin.apps.device.' . $column),
                'data' => array_map(static fn (string $day): int => $byDay[$day][$column] ?? 0, $days),
                'borderColor' => $color,
                'backgroundColor' => $color,
                'borderWidth' => 2,
                'pointRadius' => 0,
                'pointHitRadius' => 12,
                'tension' => 0,
            ];
        }

        return $this->chart(Chart::TYPE_LINE, $days, $datasets, stacked: false);
    }

    /**
     * @param list<array{string, string, int}> $rows day, group, value
     * @param array<string, string> $colors group => colour, in the order they are stacked
     */
    private function stacked(array $rows, array $colors, string $labelPrefix, DateTimeImmutable $from, DateTimeImmutable $to): Chart
    {
        $values = [];

        foreach ($rows as [$day, $group, $value]) {
            $values[$group][$day] = ($values[$group][$day] ?? 0) + $value;
        }

        $days = self::days($from, $to);
        $datasets = [];

        foreach ([...$colors, self::UNKNOWN => self::UNKNOWN_COLOR] as $group => $color) {
            if (!isset($values[$group])) {
                continue;
            }

            $datasets[] = [
                'label' => $this->translator->trans($labelPrefix . $group),
                'data' => array_map(static fn (string $day): int => $values[$group][$day] ?? 0, $days),
                'backgroundColor' => $color,
                'borderColor' => '#fff',
                'borderWidth' => ['top' => 1],
                'maxBarThickness' => 24,
            ];
        }

        return $this->chart(Chart::TYPE_BAR, $days, $datasets, stacked: true);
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
    private function chart(string $type, array $days, array $datasets, bool $stacked): Chart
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
                'legend' => ['display' => count($datasets) > 1, 'position' => 'bottom'],
            ],
        ]);

        return $chart;
    }
}
