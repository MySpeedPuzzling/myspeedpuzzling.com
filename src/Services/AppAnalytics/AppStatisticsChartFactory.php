<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\AppAnalytics;

use DateInterval;
use DatePeriod;
use DateTimeImmutable;
use SpeedPuzzling\Web\Value\AppUserType;
use SpeedPuzzling\Web\Value\ClientDevice;
use Symfony\UX\Chartjs\Builder\ChartBuilderInterface;
use Symfony\UX\Chartjs\Model\Chart;

/**
 * The daily chart of /admin/apps and the English labels of its devices and app user types.
 */
final readonly class AppStatisticsChartFactory
{
    private const string UNKNOWN = 'unknown';

    private const array DEVICE_COLORS = [
        ClientDevice::IosApp->value => '#4e54c8',
        ClientDevice::AndroidApp->value => '#3aa76d',
        ClientDevice::WebIos->value => '#f0a33a',
        ClientDevice::WebAndroid->value => '#2b9bd3',
        ClientDevice::WebComputer->value => '#8a5cd0',
    ];

    /** The admin pages are English only */
    public const array DEVICE_LABELS = [
        ClientDevice::IosApp->value => 'iOS app',
        ClientDevice::AndroidApp->value => 'Android app',
        ClientDevice::WebIos->value => 'Web on an iPhone',
        ClientDevice::WebAndroid->value => 'Web on Android',
        ClientDevice::WebComputer->value => 'Web on a computer',
        'web' => 'Web',
        self::UNKNOWN => 'Web, device not recorded',
    ];

    public const array TYPE_LABELS = [
        AppUserType::NewPlayer->value => 'New account',
        AppUserType::Free->value => 'Free player',
        AppUserType::Trial->value => 'On a free trial',
        AppUserType::Paid->value => 'Paying member',
        AppUserType::Granted->value => 'Member without a subscription',
        self::UNKNOWN => 'Not recorded',
    ];

    public function __construct(
        private ChartBuilderInterface $chartBuilder,
    ) {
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
                'label' => self::DEVICE_LABELS[$column],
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
