<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\MspRating;

use SpeedPuzzling\Web\Results\RatingHistory;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Value\ChartColour;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Chartjs\Builder\ChartBuilderInterface;
use Symfony\UX\Chartjs\Model\Chart;

/**
 * The rating card's and the profile's two small charts (docs/features/msp-rating-history.md): the rating, and the place
 * on a reversed axis (#1 on top, so up is better on both). Day by day from the stored snapshots, the formula changes and
 * dashed day lines when there are any (markers(), drawn by leaderboard_chart_controller.js). Tooltips and
 * ticks are written here as text (comparison_chart_controller.js) - nothing is formatted in the browser.
 */
readonly final class RatingHistoryChartFactory
{
    // The site's primary colour ($primary)
    private const string LINE = '#fe696a';
    private const string FILL = 'rgba(254, 105, 106, 0.12)';
    private const string FILL_SMALL = 'rgba(254, 105, 106, 0.14)';
    private const string INK = ChartColour::Ink->value;
    private const string INK_MUTED = ChartColour::InkSoft->value;
    private const string GRID = ChartColour::Grid->value;
    private const string TOOLTIP_BACKGROUND = ChartColour::Hint->value;

    public function __construct(
        private ChartBuilderInterface $chartBuilder,
        private TranslatorInterface $translator,
        private EventsPageDates $dates,
    ) {
    }

    /**
     * $small: only the line, no axes or grid - the rating card writes the first and the last day under it
     *
     * @return null|array{rating: Chart, place: null|Chart} null with fewer than two stored days; no place chart without
     *     two days on the ladder
     */
    public function charts(RatingHistory $history, bool $small = false): null|array
    {
        if (count($history->days) < 2) {
            return null;
        }

        $labels = [];
        $ratings = [];
        $places = [];
        $ratingTooltips = [];
        $placeTooltips = [];

        foreach ($history->days as $day) {
            $title = $this->dates->format($day['date'], 'yMMMd');
            $labels[] = $this->dates->format($day['date'], 'MMMd');
            $ratings[] = $day['rating'];
            $places[] = $day['place'];
            $ratingTooltips[] = ['title' => $title, 'lines' => [$this->translator->trans('msp_rating.chart.rating_tooltip', ['%rating%' => $day['rating']])]];
            $placeTooltips[] = ['title' => $title, 'lines' => [$day['place'] !== null
                ? $this->translator->trans('msp_rating.chart.place_tooltip', ['%place%' => $day['place']])
                : $this->translator->trans('msp_rating.chart.not_on_ladder')]];
        }

        $markers = $this->markers();

        [$ratingMin, $ratingMax, $ratingTicks] = self::niceTicks(min($ratings) - 5, max($ratings) + 5, 3);
        $rating = $this->line($labels, $ratings, [$ratingMin, $ratingMax], $ratingTicks, false, $ratingTooltips, $markers, $small);

        $knownPlaces = array_values(array_filter($places, static fn (null|int $place): bool => $place !== null));
        $place = null;

        if (count($knownPlaces) >= 2) {
            [, $placeMax, $placeTicks] = self::niceTicks(1, max($knownPlaces), 3);
            $placeMin = max(1, min($knownPlaces) - 1);
            $placeTicks = array_values(array_filter($placeTicks, static fn (int $tick): bool => $tick >= $placeMin));
            $place = $this->line($labels, $places, [$placeMin, $placeMax], $placeTicks, true, $placeTooltips, $markers, $small);
        }

        return ['rating' => $rating, 'place' => $place];
    }

    /**
     * The dashed day lines on the charts: none for now. The formula changes are not marked - a dashed "Formula update"
     * meant nothing to players (Jan, 2026-10-20; MspRatingTimeline::markersBetween() still lists them, label
     * msp_rating.chart.formula_marker), and seasons get no line until their design is decided (docs/features/leaderboards.md).
     *
     * @return list<array{kind: string, position: float, label: string, color: string, dashed: bool}>
     */
    private function markers(): array
    {
        return [];
    }

    /**
     * @param list<string> $labels
     * @param list<null|int> $data
     * @param array{0: int, 1: int} $range
     * @param list<int> $ticks
     * @param list<array{title: string, lines: list<string>}> $tooltips
     * @param list<array{kind: string, position: float, label: string, color: string, dashed: bool}> $markers
     */
    private function line(array $labels, array $data, array $range, array $ticks, bool $reverse, array $tooltips, array $markers, bool $small): Chart
    {
        $chart = $this->chartBuilder->createChart(Chart::TYPE_LINE);
        $chart->setData([
            'labels' => $labels,
            'datasets' => [[
                'data' => $data,
                'borderColor' => self::LINE,
                'backgroundColor' => $small ? self::FILL_SMALL : self::FILL,
                // Under the line on both charts - Chart.js's 'start' is the bottom edge, also on the reversed place axis
                'fill' => 'start',
                'borderWidth' => $small ? 2.5 : 2,
                'pointRadius' => 0,
                'pointHoverRadius' => 4,
                'pointHitRadius' => 6,
                'spanGaps' => false,
            ]],
        ]);
        $chart->setOptions([
            'maintainAspectRatio' => false,
            'animation' => false,
            // Room above the plot for the markers' labels
            'layout' => ['padding' => ['top' => $markers !== [] ? 16 : 4]],
            'interaction' => ['mode' => 'index', 'intersect' => false],
            'scales' => [
                'x' => [
                    'display' => !$small,
                    'grid' => ['display' => false],
                    'border' => ['color' => self::GRID],
                    'ticks' => ['color' => self::INK_MUTED, 'font' => ['size' => 11], 'maxRotation' => 0, 'autoSkip' => true, 'autoSkipPadding' => 16],
                ],
                'y' => [
                    'display' => !$small,
                    'type' => 'linear',
                    'reverse' => $reverse,
                    'min' => $range[0],
                    'max' => $range[1],
                    'grid' => ['color' => self::GRID, 'drawTicks' => false],
                    'border' => ['display' => false],
                    'ticks' => ['color' => self::INK_MUTED, 'font' => ['size' => 11], 'padding' => 6],
                ],
            ],
            'plugins' => [
                'legend' => ['display' => false],
                'tooltip' => [
                    'backgroundColor' => self::TOOLTIP_BACKGROUND,
                    'padding' => 8,
                    'boxPadding' => 4,
                    'displayColors' => false,
                ],
                'comparisonChart' => [
                    'tooltips' => [$tooltips],
                    'ticks' => ['y' => array_map(static fn (int $tick): array => [$tick, $reverse ? '#' . $tick : (string) $tick], $ticks)],
                    'labelColor' => self::INK,
                ],
                'leaderboardMarkers' => ['markers' => $markers],
            ],
        ]);

        return $chart;
    }

    /**
     * Round ticks covering [$low, $high]: about $count steps of 1, 2, 5 × 10^n
     *
     * @return array{0: int, 1: int, 2: list<int>}
     */
    private static function niceTicks(int $low, int $high, int $count): array
    {
        if ($high <= $low) {
            $high = $low + 1;
        }

        $raw = ($high - $low) / $count;
        $magnitude = 10 ** floor(log10($raw));
        $step = 1;

        foreach ([1, 2, 5, 10] as $factor) {
            $step = (int) max(1, $factor * $magnitude);

            if ($factor * $magnitude >= $raw) {
                break;
            }
        }

        $min = (int) (floor($low / $step) * $step);
        $max = (int) (ceil($high / $step) * $step);
        $ticks = [];

        for ($value = $min; $value <= $max; $value += $step) {
            $ticks[] = $value;
        }

        return [$min, $max, $ticks];
    }
}
