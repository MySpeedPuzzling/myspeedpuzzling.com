<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use DateTimeImmutable;
use IntlDateFormatter;
use SpeedPuzzling\Web\Query\CountPlayerSolves;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFieldCountLine;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFilterOption;
use SpeedPuzzling\Web\Services\DateLocale;
use SpeedPuzzling\Web\Services\OwnFieldFilter\OwnFieldFilterOptions;
use SpeedPuzzling\Web\Services\OwnFieldFilter\OwnFieldFilterSql;
use SpeedPuzzling\Web\Services\OwnFieldFilter\OwnFieldMatches;
use SpeedPuzzling\Web\Services\PlayersToday;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\FilterPill;
use SpeedPuzzling\Web\Value\OwnFieldFilter;
use SpeedPuzzling\Web\Services\Statistics\PlayerStatisticsReportBuilder;
use SpeedPuzzling\Web\Value\PlainNumber;
use SpeedPuzzling\Web\Value\Statistics\PlayerStatisticsReport;
use SpeedPuzzling\Web\Value\Statistics\StatisticsActivityBucket;
use SpeedPuzzling\Web\Value\Statistics\StatisticsFilters;
use SpeedPuzzling\Web\Value\Statistics\StatisticsPeriod;
use SpeedPuzzling\Web\Value\Statistics\StatisticsScope;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\Metadata\UrlMapping;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * The statistics page (docs/features/player-statistics.md): the player's raw numbers for a period, a scope and the
 * members' filters. Every choice is a prop in the URL (the Insights pattern - no page visit, so the apps push no new
 * screen); members-only values are stripped for everybody else and never reach the report.
 */
#[AsLiveComponent]
final class PlayerStatistics
{
    use DefaultActionTrait;

    /** Earliest year a period may start in - older dates are data-entry typos (PlayerStatisticsController) */
    public const int MINIMUM_YEAR = 2000;

    #[LiveProp]
    public null|string $playerId = null;

    #[LiveProp]
    public bool $streakOptedOut = false;

    /**
     * The player has no skill tier nor rating (player_profile/_standing_cards.html.twig). Readable in the page, so the reason
     * ('opted_out' | 'private') is there for the owner alone, everybody else's says 'no_cards'
     */
    #[LiveProp]
    public null|string $outOfRankings = null;

    #[LiveProp(writable: true, url: true)]
    public null|int $year = null;

    #[LiveProp(writable: true, url: true)]
    public null|int $month = null;

    /** null, never false: the URL keeps only what is on (http_build_query drops a null) */
    #[LiveProp(writable: true, url: new UrlMapping(as: 'show-all'))]
    public null|bool $showAll = null;

    /** A member's own dates, Y-m-d - both set = the period is that range */
    #[LiveProp(writable: true, url: true)]
    public null|string $from = null;

    #[LiveProp(writable: true, url: true)]
    public null|string $to = null;

    #[LiveProp(writable: true, url: true)]
    public null|string $scope = null;

    /** @var list<string> */
    #[LiveProp(writable: true, url: true)]
    public array $pieces = [];

    /** @var list<string> */
    #[LiveProp(writable: true, url: true)]
    public array $brands = [];

    #[LiveProp(writable: true, url: true)]
    public null|string $firstTries = null;

    #[LiveProp(writable: true, url: true)]
    public null|string $unboxed = null;

    #[LiveProp(writable: true, url: true)]
    public null|string $where = null;

    #[LiveProp(writable: true, url: true)]
    public null|string $timing = null;

    /**
     * The owner's own fields (docs/features/own-field-filters.md F1, F5, F6): field id => spec, `?f[<id>]=…`. Only for
     * the signed-in owner who is a member - stripped for everybody else, like every members' filter
     *
     * @var array<string, string>
     */
    #[LiveProp(writable: true, url: new UrlMapping(as: OwnFieldFilter::PARAM))]
    public array $own = [];

    // --- Computed per request, read by the template ------------------------------------------------------------------

    public bool $isMember = false;

    public bool $isOwner = false;

    public null|PlayerStatisticsReport $report = null;

    /** @var list<OwnFieldCountLine> the owner's own fields counted for the period - the owner who is a member only */
    public array $ownCounts = [];

    /** @var array<string, string> the owner's own fields that filter the page: field id => its name and what is chosen */
    public array $ownChosen = [];

    /** @var array<string, int> 'Y-m' => solves, newest first */
    public array $solvesPerMonth = [];

    public null|DateTimeImmutable $firstResultDate = null;

    /** Not one result, whatever the period: nothing to switch between, to filter or to step through */
    public bool $nothingSolvedEver = false;

    /** A short key of the state - the chart container carries it, so a change rebuilds the chart, never morphs it */
    public string $stateKey = '';

    private bool $loaded = false;

    private bool $contextLoaded = false;

    private null|DateTimeImmutable $today = null;

    public function __construct(
        readonly private PlayerStatisticsReportBuilder $reportBuilder,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PlayersToday $playersToday,
        readonly private TranslatorInterface $translator,
        readonly private OwnFieldFilterOptions $ownFieldFilterOptions,
        readonly private OwnFieldMatches $ownFieldMatches,
        readonly private CountPlayerSolves $countPlayerSolves,
    ) {
    }

    #[PostMount]
    public function initialize(): void
    {
        $this->load();
    }

    #[PreReRender]
    public function prepare(): void
    {
        if ($this->loaded === false) {
            $this->load();
        }
    }

    /**
     * The Month · Year · All time switch: the month or year of what is shown now
     */
    #[LiveAction]
    public function showPeriod(#[LiveArg] string $kind): void
    {
        $this->loadContext();
        $period = $this->period();
        $now = $this->now();
        $this->clearRange();

        if ($kind === StatisticsPeriod::ALL) {
            $this->showAll = true;
            $this->year = null;
            $this->month = null;
        } elseif ($kind === StatisticsPeriod::YEAR) {
            $this->showAll = null;
            $this->year = (int) ($period->kind === StatisticsPeriod::ALL ? $now : $period->to)->format('Y');
            $this->month = null;
        } else {
            $this->showAll = null;
            $year = (int) ($period->kind === StatisticsPeriod::ALL ? $now : $period->to)->format('Y');
            $this->year = $year;
            $this->month = $this->newestMonthWithSolves($year) ?? ($year === (int) $now->format('Y') ? (int) $now->format('n') : 12);
        }

        $this->loaded = false;
    }

    /**
     * ‹ › next to the period: the month or year before or after, never past today or before the first result
     */
    #[LiveAction]
    public function step(#[LiveArg] int $direction): void
    {
        $this->loadContext();
        $period = $this->period();
        $direction = $direction < 0 ? -1 : 1;

        if ($period->kind === StatisticsPeriod::MONTH) {
            $target = $period->from->modify(sprintf('%+d month', $direction));
            $this->selectMonth((int) $target->format('Y'), (int) $target->format('n'));
        } elseif ($period->kind === StatisticsPeriod::YEAR) {
            $this->selectYear((int) $period->from->format('Y') + $direction);
        }
    }

    #[LiveAction]
    public function selectMonth(#[LiveArg] int $year, #[LiveArg] int $month): void
    {
        $this->clearRange();
        $this->showAll = null;
        $this->year = $year;
        $this->month = $month;
        $this->loaded = false;
    }

    #[LiveAction]
    public function selectYear(#[LiveArg] int $year): void
    {
        $this->clearRange();
        $this->showAll = null;
        $this->year = $year;
        $this->month = null;
        $this->loaded = false;
    }

    /**
     * "Clear filters": every members' filter off - the period and the scope stay
     */
    #[LiveAction]
    public function clearFilters(): void
    {
        $this->pieces = [];
        $this->brands = [];
        $this->firstTries = null;
        $this->unboxed = null;
        $this->where = null;
        $this->timing = null;
        $this->own = [];
        $this->loaded = false;
    }

    /**
     * "Clear all" of the empty place: the kind goes with the filters, so nothing is left that could empty the page again
     */
    #[LiveAction]
    public function clearFiltersAndKind(): void
    {
        $this->clearFilters();
        $this->scope = StatisticsScope::All->queryValue();
    }

    /**
     * A chip of the "My fields" section: its value added to the field's filter, or taken away
     */
    #[LiveAction]
    public function toggleOwn(#[LiveArg] string $field, #[LiveArg] string $token): void
    {
        $this->own = OwnFieldFilter::fromUserInput($this->own)->toggled($field, $token)->specs();
        $this->loaded = false;
    }

    /**
     * All · Solo · Pair · Team - buttons, not Live radios: a radio's "" never equals the prop's null, so "All" would
     * never show as chosen
     */
    #[LiveAction]
    public function selectScope(#[LiveArg] string $scope): void
    {
        $this->scope = StatisticsScope::fromQuery($scope)->queryValue();
        $this->loaded = false;
    }

    /**
     * The × of a chosen filter's pill
     */
    #[LiveAction]
    public function removeFilter(#[LiveArg] string $filter, #[LiveArg] null|string $value = null): void
    {
        match ($filter) {
            'pieces' => $this->pieces = array_values(array_diff($this->pieces, [(string) $value])),
            'brand' => $this->brands = array_values(array_diff($this->brands, [(string) $value])),
            'where' => $this->where = null,
            'timing' => $this->timing = null,
            'own' => $this->own = array_diff_key($this->own, [(string) $value => true]),
            default => null,
        };

        $this->loaded = false;
    }

    /**
     * The filters above the numbers (docs/design-system/filters.md), for members: one that could take nothing away in this
     * period is not there, a chosen one always is
     *
     * @return list<FilterPill>
     */
    public function getFilterPills(): array
    {
        if ($this->isMember === false || $this->report === null) {
            return [];
        }

        $filters = $this->report->filters;
        $counts = $this->report->optionCounts;
        /** @var array<string, list<FilterPill>> $chosen */
        $chosen = [];

        foreach ($filters->pieces as $pieces) {
            $chosen['pieces'][] = FilterPill::chosen('pieces', 'pieces', 'puzzle_search.chips.pieces', ['%pieces%' => (string) $pieces], value: (string) $pieces);
        }

        foreach ($filters->brands as $brand) {
            $chosen['brand'][] = FilterPill::chosen('brand', 'brand', $brand, isName: true, value: $brand);
        }

        if ($filters->where !== null) {
            $chosen['where'][] = FilterPill::chosen('where', 'event', 'statistics.page.filter.where_' . $filters->where);
        }

        if ($filters->timing !== null) {
            $chosen['timing'][] = FilterPill::chosen('timing', 'time', 'statistics.page.filter.timing_' . $filters->timing);
        }

        foreach ($this->ownChosen as $id => $words) {
            $chosen['own'][] = FilterPill::chosen('own', 'data', $words, isName: true, value: $id);
        }

        $offered = [
            count($this->report->sizeOptions) > 1 ? FilterPill::opens('pieces', 'pieces', 'puzzle_search.filters.pieces') : null,
            count($this->report->brandOptions) > 1 ? FilterPill::opens('brand', 'brand', 'forms.brand') : null,
            $filters->onlyFirstTries || $counts['first_tries'] > 0 ? new FilterPill('first_tries', 'first', 'filters.first_tries', $filters->onlyFirstTries) : null,
            $filters->onlyUnboxed || $counts['unboxed'] > 0 ? new FilterPill('unboxed', 'unboxed', 'filters.unboxed', $filters->onlyUnboxed) : null,
            $counts['events'] > 0 && $counts['home'] > 0 ? FilterPill::opens('where', 'event', 'statistics.page.filter.where') : null,
            $counts['timed'] > 0 && $counts['relax'] > 0 ? FilterPill::opens('timing', 'time', 'statistics.page.filter.timing') : null,
            $this->ownCounts !== [] ? FilterPill::opens('own', 'data', 'own_field_filter.heading') : null,
        ];

        return [
            ...array_merge(...array_values($chosen)),
            ...array_values(array_filter($offered, static fn (null|FilterPill $pill): bool => $pill !== null && isset($chosen[$pill->key]) === false)),
        ];
    }

    /**
     * A tap on a yes/no pill, and "How you puzzled" rows filter the page by themselves (members): a second tap takes the
     * filter off
     */
    #[LiveAction]
    public function filterBy(#[LiveArg] string $filter): void
    {
        match ($filter) {
            'first_tries' => $this->firstTries = $this->firstTries === '1' ? null : '1',
            'unboxed' => $this->unboxed = $this->unboxed === '1' ? null : '1',
            'at_events' => $this->where = $this->where === StatisticsFilters::WHERE_EVENTS ? null : StatisticsFilters::WHERE_EVENTS,
            'relax' => $this->timing = $this->timing === StatisticsFilters::TIMING_RELAX ? null : StatisticsFilters::TIMING_RELAX,
            default => null,
        };

        $this->loaded = false;
    }

    public function canStepBack(): bool
    {
        $period = $this->report?->period;

        if ($period === null || $this->firstResultDate === null || !in_array($period->kind, [StatisticsPeriod::MONTH, StatisticsPeriod::YEAR], true)) {
            return false;
        }

        $first = $period->kind === StatisticsPeriod::MONTH
            ? $this->firstResultDate->modify('first day of this month')->setTime(0, 0)
            : $this->firstResultDate->setDate((int) $this->firstResultDate->format('Y'), 1, 1)->setTime(0, 0);

        return $period->from > $first;
    }

    public function canStepForward(): bool
    {
        $period = $this->report?->period;

        if ($period === null || !in_array($period->kind, [StatisticsPeriod::MONTH, StatisticsPeriod::YEAR], true)) {
            return false;
        }

        return $period->to < $this->now();
    }

    /**
     * The picker's years, newest first: from the first result's year to this year
     *
     * @return list<int>
     */
    public function pickerYears(): array
    {
        $current = (int) $this->now()->format('Y');
        $first = $this->firstResultDate !== null ? (int) $this->firstResultDate->format('Y') : $current;

        return range($current, min($first, $current));
    }

    /**
     * The year the picker opens on: the shown one
     */
    public function pickerYear(): int
    {
        $period = $this->report?->period;

        return (int) ($period === null || $period->kind === StatisticsPeriod::ALL ? $this->now() : $period->to)->format('Y');
    }

    public function solvesInYear(int $year): int
    {
        $sum = 0;

        foreach ($this->solvesPerMonth as $month => $solves) {
            if (str_starts_with((string) $month, $year . '-')) {
                $sum += $solves;
            }
        }

        return $sum;
    }

    public function solvesInMonth(int $year, int $month): int
    {
        return $this->solvesPerMonth[sprintf('%04d-%02d', $year, $month)] ?? 0;
    }

    public function isFutureMonth(int $year, int $month): bool
    {
        return sprintf('%04d-%02d', $year, $month) > $this->now()->format('Y-m');
    }

    /**
     * The day and time it is for the player the page is about: their month, whoever looks
     */
    public function now(): DateTimeImmutable
    {
        assert($this->playerId !== null);

        return $this->today ??= $this->playersToday->of($this->playerId);
    }

    /**
     * The chart's data for the Stimulus controller: labels, the three series, the bars that open a month, and whether
     * the last bar is still running (today, this month, this year - drawn lighter, so it never reads as a slump)
     *
     * @return array{granularity: string, partial: bool, labels: list<string>, keys: list<string>, puzzles: list<int>, time: list<int>, pieces: list<int>}
     */
    public function chartData(): array
    {
        $activity = $this->report->activity ?? [];

        return [
            'granularity' => $this->report?->period->granularity() ?? 'day',
            'partial' => $this->lastBucketIsRunning(),
            'labels' => array_map(fn (StatisticsActivityBucket $bucket): string => $this->formatBucket($bucket, ['day' => 'd', 'month' => 'LLL', 'year' => 'y']), $activity),
            'keys' => array_map(static fn (StatisticsActivityBucket $bucket): string => $bucket->key(), $activity),
            'puzzles' => array_map(static fn (StatisticsActivityBucket $bucket): int => $bucket->solves, $activity),
            'time' => array_map(static fn (StatisticsActivityBucket $bucket): int => $bucket->seconds, $activity),
            'pieces' => array_map(static fn (StatisticsActivityBucket $bucket): int => $bucket->pieces, $activity),
        ];
    }

    /**
     * The chart's tooltips, in the page's language: a title per bar and each metric's value in words
     *
     * @return array{titles: list<string>, puzzles: list<string>, time: list<string>, pieces: list<string>}
     */
    public function chartTips(): array
    {
        $activity = $this->report->activity ?? [];
        $patterns = ['day' => 'EEE d MMM', 'month' => 'LLLL y', 'year' => 'y'];

        $titles = array_map(fn (StatisticsActivityBucket $bucket): string => $this->formatBucket($bucket, $patterns), $activity);

        if ($titles !== [] && $this->lastBucketIsRunning()) {
            $titles[count($titles) - 1] .= ' · ' . $this->translator->trans('statistics.page.activity.so_far');
        }

        return [
            'titles' => $titles,
            'puzzles' => array_map(fn (StatisticsActivityBucket $bucket): string => $this->translator->trans('statistics.page.puzzles_count', ['%count%' => $bucket->solves, '%number%' => PlainNumber::format($bucket->solves)]), $activity),
            'time' => array_map(fn (StatisticsActivityBucket $bucket): string => $this->duration($bucket->seconds), $activity),
            'pieces' => array_map(fn (StatisticsActivityBucket $bucket): string => $this->translator->trans('statistics.page.pieces_count', ['%count%' => $bucket->pieces, '%number%' => PlainNumber::format($bucket->pieces)]), $activity),
        ];
    }

    private function lastBucketIsRunning(): bool
    {
        return $this->report !== null && $this->report->activity !== [] && $this->report->period->to > $this->now();
    }

    /**
     * A bar's date in the page's language, in the bucket's own zone (the day it starts on, never moved by a conversion)
     *
     * @param array{day: string, month: string, year: string} $patterns
     */
    private function formatBucket(StatisticsActivityBucket $bucket, array $patterns): string
    {
        $formatter = new IntlDateFormatter(DateLocale::of(\Locale::getDefault()), IntlDateFormatter::NONE, IntlDateFormatter::NONE, $bucket->start->getTimezone()->getName(), null, $patterns[$bucket->granularity]);
        $formatted = $formatter->format($bucket->start);

        return is_string($formatted) ? trim($formatted, '.') : $bucket->key();
    }

    private function duration(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $hours > 0
            ? $this->translator->trans('statistics.page.hours_minutes', ['%hours%' => PlainNumber::format($hours), '%minutes%' => $minutes])
            : $this->translator->trans('statistics.page.minutes', ['%minutes%' => $minutes]);
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }

        $this->loaded = true;
        $this->loadContext();
        assert($this->playerId !== null);

        $period = $this->period();
        $scope = StatisticsScope::fromQuery($this->scope);

        // Free viewers: the period and the scope only (docs/features/player-statistics.md D5)
        $filters = $this->isMember
            ? StatisticsFilters::fromQuery($this->pieces, $this->brands, $this->firstTries, $this->unboxed, $this->where, $this->timing)
            : StatisticsFilters::none();

        // The owner's own fields - the signed-in owner who is a member only; their values are read for them alone
        $ownSql = null;
        $ownSetup = null;
        $ownFilter = new OwnFieldFilter();

        if ($this->isOwner && $this->isMember) {
            $ownSetup = $this->ownFieldFilterOptions->onResultsOfSignedInViewer();
            $ownFilter = $ownSetup->normalised(OwnFieldFilter::fromUserInput($this->own));
            $ownSql = OwnFieldFilterSql::onResults($ownFilter, $ownSetup, null);
            $filters = $filters->withOnlyResults($this->ownFieldMatches->resultsOfSignedInViewer($ownSql));
        }

        $report = $this->reportBuilder->build($this->playerId, $period, $scope, $filters, withHistory: $this->isMember);
        $this->report = $report;
        $this->reflect($period, $scope, $filters);
        $this->own = $ownFilter->specs();
        $this->ownChosen = [];

        foreach ($ownSetup->filters ?? [] as $field) {
            $condition = $ownFilter->of($field->id());

            if ($condition !== null) {
                $values = array_filter($field->options, static fn (OwnFilterOption $option): bool => $condition->has($option->token));
                $this->ownChosen[$field->id()] = $values === [] ? $field->label : $field->label . ': ' . implode(', ', array_column($values, 'label'));
            }
        }

        $this->ownCounts = [];

        if ($ownSetup !== null && $ownSetup->countable() !== [] && $report->resultIdsBeforeOwnFields !== []) {
            $this->ownCounts = $ownSetup->countLines(
                $this->ownFieldMatches->countsOfSignedInViewer($ownSql, $ownSetup->countable(), $report->resultIdsBeforeOwnFields),
                $ownFilter,
            );
        }

        $this->stateKey = substr(md5(serialize([
            $period->kind,
            $period->from->format('Y-m-d'),
            $period->to->format('Y-m-d'),
            $scope->value,
            $filters->withOnlyResults(null),
            $this->own,
        ])), 0, 8);
    }

    /**
     * Who looks and the player's months - what the period needs, before any report
     */
    private function loadContext(): void
    {
        if ($this->contextLoaded) {
            return;
        }

        $this->contextLoaded = true;
        assert($this->playerId !== null);

        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $this->isMember = $profile !== null && $profile->activeMembership;
        $this->isOwner = $profile !== null && $profile->playerId === $this->playerId;

        $this->solvesPerMonth = $this->getPlayerSolvedPuzzles->countSolvesPerMonth($this->playerId);
        $this->firstResultDate = $this->getPlayerSolvedPuzzles->getOldestResultDate($this->playerId);

        $minimum = new DateTimeImmutable(sprintf('%04d-01-01', self::MINIMUM_YEAR));
        if ($this->firstResultDate !== null && $this->firstResultDate < $minimum) {
            $this->firstResultDate = $minimum;
        }

        // Results may all be without a date: they are in "All time" only, so its switch has to stay
        $this->nothingSolvedEver = $this->firstResultDate === null && $this->countPlayerSolves->hasAnyResult($this->playerId) === false;
    }

    private function period(): StatisticsPeriod
    {
        $now = $this->now();
        $currentYear = (int) $now->format('Y');

        if ($this->isMember && $this->from !== null && $this->to !== null) {
            $from = self::date($this->from);
            $to = self::date($this->to);
            $minimum = new DateTimeImmutable(sprintf('%04d-01-01', self::MINIMUM_YEAR));

            if ($from !== null && $to !== null) {
                if ($from > $to) {
                    [$from, $to] = [$to, $from];
                }

                if ($from < $minimum) {
                    $from = $minimum;
                }

                if ($to > $now) {
                    $to = $now;
                }

                if ($from <= $to) {
                    return StatisticsPeriod::range($from, $to);
                }
            }
        }

        if ($this->showAll === true) {
            return StatisticsPeriod::allTime($this->firstResultDate ?? $now, $now);
        }

        $yearValid = $this->year !== null && $this->year >= self::MINIMUM_YEAR && $this->year <= $currentYear;

        if ($yearValid && $this->month !== null && $this->month >= 1 && $this->month <= 12) {
            if (sprintf('%04d-%02d', $this->year, $this->month) <= $now->format('Y-m')) {
                return StatisticsPeriod::month($this->year, $this->month);
            }
        }

        if ($yearValid && ($this->month === null || $this->month === 0)) {
            return StatisticsPeriod::year($this->year);
        }

        return StatisticsPeriod::month($currentYear, (int) $now->format('n'));
    }

    /**
     * What is shown back into the props, so the URL says exactly what the page shows
     */
    private function reflect(StatisticsPeriod $period, StatisticsScope $scope, StatisticsFilters $filters): void
    {
        $this->showAll = $period->kind === StatisticsPeriod::ALL ? true : null;
        $this->year = in_array($period->kind, [StatisticsPeriod::MONTH, StatisticsPeriod::YEAR], true) ? (int) $period->from->format('Y') : null;
        $this->month = $period->kind === StatisticsPeriod::MONTH ? (int) $period->from->format('n') : null;
        if ($period->kind === StatisticsPeriod::RANGE) {
            $this->from = $period->from->format('Y-m-d');
            $this->to = $period->to->format('Y-m-d');
        } elseif ($this->isMember && ($this->from === null) !== ($this->to === null)) {
            // A member picks the two dates one by one, each a request of its own: keep the first until the second comes
            $this->from = $this->from !== null && self::date($this->from) !== null ? $this->from : null;
            $this->to = $this->to !== null && self::date($this->to) !== null ? $this->to : null;
        } else {
            $this->from = null;
            $this->to = null;
        }
        $this->scope = $scope->queryValue();
        $this->pieces = array_map(static fn (int $pieces): string => (string) $pieces, $filters->pieces);
        $this->brands = $filters->brands;
        $this->firstTries = $filters->onlyFirstTries ? '1' : null;
        $this->unboxed = $filters->onlyUnboxed ? '1' : null;
        $this->where = $filters->where;
        $this->timing = $filters->timing;
    }

    private function clearRange(): void
    {
        $this->from = null;
        $this->to = null;
    }

    private function newestMonthWithSolves(int $year): null|int
    {
        foreach (array_keys($this->solvesPerMonth) as $month) {
            if (str_starts_with((string) $month, $year . '-')) {
                return (int) substr((string) $month, 5, 2);
            }
        }

        return null;
    }

    private static function date(string $value): null|DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
