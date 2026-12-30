<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component\Chart;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetPlayerChartData;
use SpeedPuzzling\Web\Results\PlayerSoloCounts;
use SpeedPuzzling\Web\Value\ChartColour;
use SpeedPuzzling\Web\Value\ChartTimePeriodType;
use SpeedPuzzling\Web\Value\FilterPill;
use Symfony\UX\Chartjs\Builder\ChartBuilderInterface;
use Symfony\UX\Chartjs\Model\Chart;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

#[AsLiveComponent]
final class PlayerAverageTimeChart
{
    use DefaultActionTrait;

    #[LiveProp]
    public null|string $playerId = null;

    /** A brand's id, '' = every brand */
    #[LiveProp(writable: true)]
    public null|string $brand = '';

    #[LiveProp(writable: true)]
    public string $interval = 'month';

    #[LiveProp(writable: true)]
    public null|int $pieces = null;

    #[LiveProp(writable: true)]
    public bool $onlyFirstTries = false;

    /** The piece count the player solves the most: the chart starts with it, another one is a filter */
    #[LiveProp]
    public int $usualPieces = 500;

    /** @var array<string, PlayerSoloCounts> */
    private array $soloCounts = [];

    private null|Chart $chart = null;

    public function __construct(
        readonly private ChartBuilderInterface $chartBuilder,
        readonly private GetPlayerChartData $getPlayerChartData,
    ) {
    }

    #[PostMount]
    public function startWithTheUsualPieces(): void
    {
        $this->usualPieces = $this->soloCounts()->piecesCounts(null)[0] ?? 500;
        $this->pieces ??= $this->usualPieces;
    }

    #[LiveAction]
    public function toggleFilter(#[LiveArg] string $filter): void
    {
        if ($filter === 'first') {
            $this->onlyFirstTries = $this->onlyFirstTries === false;
        }
    }

    #[LiveAction]
    public function removeFilter(#[LiveArg] string $filter): void
    {
        match ($filter) {
            'pieces' => $this->pieces = $this->usualPieces,
            'brand' => $this->brand = '',
            'period' => $this->interval = 'month',
            default => null,
        };
    }

    #[LiveAction]
    public function clearFilters(): void
    {
        $this->pieces = $this->usualPieces;
        $this->brand = '';
        $this->interval = 'month';
        $this->onlyFirstTries = false;
    }

    /**
     * Only what can change this chart: none while the player has no times for it
     *
     * @return list<FilterPill>
     */
    public function getFilterPills(): array
    {
        $brands = $this->availableBrands();
        $brand = $this->brandId();
        $isAnyOn = $this->getPieces() !== $this->usualPieces || $brand !== null || $this->interval === 'week' || $this->onlyFirstTries;
        $hasTimes = $isAnyOn || $this->hasTimes();
        $pills = [];

        if ($this->getPieces() !== $this->usualPieces) {
            $pills[] = FilterPill::chosen('pieces', 'pieces', 'puzzle_search.chips.pieces', ['%pieces%' => (string) $this->getPieces()]);
        } elseif (count($this->availablePieces()) > 1) {
            $pills[] = FilterPill::opens('pieces', 'pieces', 'puzzle_search.filters.pieces');
        }

        if ($brand !== null) {
            $pills[] = isset($brands[$brand])
                ? FilterPill::chosen('brand', 'brand', $brands[$brand], isName: true)
                : FilterPill::chosen('brand', 'brand', 'forms.brand');
        } elseif ($hasTimes && count($brands) > 1) {
            $pills[] = FilterPill::opens('brand', 'brand', 'forms.brand');
        }

        if ($hasTimes) {
            $pills[] = new FilterPill('first', 'first', 'filters.first_tries', $this->onlyFirstTries);
            $pills[] = $this->interval === 'week'
                ? FilterPill::chosen('period', 'period', 'average_time_chart.per_week')
                : FilterPill::opens('period', 'period', 'records.filters.period');
        }

        return $pills;
    }

    public function hasTimes(): bool
    {
        return ($this->getChart()->getData()['labels'] ?? []) !== [];
    }

    public function getChart(): Chart
    {
        return $this->chart ??= $this->drawChart();
    }

    private function drawChart(): Chart
    {
        $chartData = [];
        $labels = [];
        $period = $this->interval === 'month' ? ChartTimePeriodType::Month : ChartTimePeriodType::Week;
        $brand = $this->brandId();

        $playerId = $this->playerId;
        assert($playerId !== null);

        $pieces = $this->getPieces();

        $playerData = $this->getPlayerChartData->getForPlayer(
            playerId: $playerId,
            brandId: $brand,
            periodType: $period,
            pieces: $pieces,
            onlyFirstTries: $this->onlyFirstTries,
        );

        foreach ($playerData as $data) {
            if ($period === ChartTimePeriodType::Week) {
                $labels[] = 'W' . $data->period->format('W/Y');
            } else {
                $labels[] = $data->period->format('m/y');
            }

            $chartData[] = $data->time;
        }

        $chart = $this->chartBuilder->createChart(Chart::TYPE_LINE);
        $chart->setData([
            'labels' => $labels,
            'datasets' => [
                [
                    'data' => $chartData,
                    'borderColor' => ChartColour::You->value,
                    'borderWidth' => 2,
                    'backgroundColor' => ChartColour::ownArea(0.2),
                    'fill' => true,
                    'cubicInterpolationMode' => 'monotone',
                    'tension' => 0.4,
                ],
            ],
        ]);

        $chart->setOptions([
            'scales' => [
                'x' => [
                    'grid' => [
                        'display' => false,
                    ],
                ],
            ],
            'plugins' => [
                'legend' => [
                    'display' => false,
                ],
            ],
        ]);

        return $chart;
    }

    /**
     * @return array<string, string> brand id => name with the number of solves
     */
    public function availableBrands(): array
    {
        return $this->soloCounts()->brands($this->getPieces());
    }

    /**
     * @return list<int>
     */
    public function availablePieces(): array
    {
        return $this->soloCounts()->piecesCounts($this->brandId());
    }

    private function brandId(): null|string
    {
        return Uuid::isValid($this->brand ?? '') ? $this->brand : null;
    }

    /**
     * Both filters' counts from one statement, read once for all solves or the first tries
     */
    private function soloCounts(): PlayerSoloCounts
    {
        $playerId = $this->playerId;
        assert($playerId !== null);

        return $this->soloCounts[$this->onlyFirstTries ? 'first' : 'all'] ??= $this->getPlayerChartData->soloCounts($playerId, $this->onlyFirstTries);
    }

    public function getPieces(): int
    {
        return $this->pieces ?? $this->usualPieces;
    }
}
