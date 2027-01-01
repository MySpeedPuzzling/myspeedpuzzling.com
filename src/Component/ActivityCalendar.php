<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetPlayerActivityCalendar;
use SpeedPuzzling\Web\Query\GetPlayerMonths;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetPlayerTimezone;
use SpeedPuzzling\Web\Results\ActivityCalendarDay;
use SpeedPuzzling\Web\Results\ActivityCalendarStreak;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Services\ActivityCalendarStreakCalculator;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedReader;
use SpeedPuzzling\Web\Services\ResolveDifficultyTiers;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ChartColour;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\ShowAll;
use Symfony\UX\Chartjs\Builder\ChartBuilderInterface;
use Symfony\UX\Chartjs\Model\Chart;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

#[AsLiveComponent]
final class ActivityCalendar
{
    use DefaultActionTrait;

    /** Solves of the month shown at first: the streak and the weekdays stay near on a phone, where they stand under them */
    public const int FIRST_ROWS = 10;

    /** ... and added by every "Show more" */
    public const int PAGE_SIZE = 50;

    #[LiveProp]
    public null|string $playerId = null;

    #[LiveProp(writable: true)]
    public null|int $year = null;

    #[LiveProp(writable: true)]
    public null|int $month = null;

    #[LiveProp(writable: true)]
    public null|string $selectedDay = null;

    #[LiveProp]
    public bool $streakOptedOut = false;

    /** Not writable: changed only by showMore() and back to the start with another month */
    #[LiveProp]
    public int $limit = self::FIRST_ROWS;

    /** @var array<string, ActivityCalendarDay> */
    public array $daysByDate = [];

    public int $monthTotalSolo = 0;

    public int $monthTotalDuo = 0;

    public int $monthTotalTeam = 0;

    public int $monthTotalFirstAttempt = 0;

    /** @var array<int, int> 0 = Mon .. 6 = Sun */
    public array $dowBuckets = [];

    public ActivityCalendarStreak $streak;

    /** @var list<SolvedPuzzle> */
    public array $selectedDaySolvings = [];

    /** @var list<SolvedPuzzle> Every solve of the month, the newest first: as many as "My months" says (GetPlayerMonths) */
    public array $monthSolves = [];

    /**
     * Difficulty tier of the listed puzzles for the images' corner - members only, null for everyone else
     *
     * @var null|array<string, DifficultyTier>
     */
    public null|array $difficultyTiers = null;

    /** Null while neither the player's time zone nor their country is known: nobody can say which hours they were */
    public null|Chart $hourOfDayChart = null;

    public function __construct(
        readonly private GetPlayerActivityCalendar $getPlayerActivityCalendar,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private GetPlayerTimezone $getPlayerTimezone,
        readonly private ActivityCalendarStreakCalculator $streakCalculator,
        readonly private ChartBuilderInterface $chartBuilder,
        readonly private ClockInterface $clock,
        readonly private ResolveDifficultyTiers $resolveDifficultyTiers,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
        $this->streak = new ActivityCalendarStreak(current: 0, longest: 0, currentStreakDates: [], longestStreakDates: []);
    }

    #[PostMount]
    #[PreReRender]
    public function populate(): void
    {
        $playerId = $this->playerId;
        assert($playerId !== null);

        $this->clampYearMonth();

        $year = $this->year;
        $month = $this->month;
        assert($year !== null && $month !== null);

        $this->daysByDate = $this->getPlayerActivityCalendar->perDayInMonth($playerId, $year, $month);

        $this->monthTotalSolo = 0;
        $this->monthTotalDuo = 0;
        $this->monthTotalTeam = 0;
        $this->monthTotalFirstAttempt = 0;

        foreach ($this->daysByDate as $day) {
            $this->monthTotalSolo += $day->soloCount;
            $this->monthTotalDuo += $day->duoCount;
            $this->monthTotalTeam += $day->teamCount;
            $this->monthTotalFirstAttempt += $day->firstAttemptCount;
        }

        $activeDays = $this->getPlayerActivityCalendar->activeDaysInMonth($playerId, $year, $month);
        // The player's own clock, whoever looks: when they log and whether their streak runs. Private, so never a property
        $playersZone = $this->getPlayerTimezone->of($playerId);
        $this->streak = $this->streakCalculator->calculateAt($activeDays, $this->clock->now()->setTimezone($playersZone ?? new DateTimeZone('UTC')));
        $this->dowBuckets = $this->getPlayerActivityCalendar->dayOfWeekBucketsInMonth($playerId, $year, $month);
        $this->hourOfDayChart = $playersZone === null
            ? null
            : $this->buildHourOfDayChart($this->getPlayerActivityCalendar->hourOfDayBucketsInMonth($playerId, $year, $month, $playersZone));

        // One reading for both lists: a chosen day is taken out of its month
        $results = $this->loadMonthResults();
        $this->monthSolves = array_values(array_filter($results, GetPlayerMonths::isListed(...)));
        $this->selectedDaySolvings = $this->resultsOfSelectedDay($results);

        $listed = $this->selectedDay === null ? $this->getShownMonthSolves() : $this->selectedDaySolvings;
        $this->difficultyTiers = $listed === []
            ? null
            : $this->resolveDifficultyTiers->forViewer(
                $this->retrieveLoggedUserProfile->getProfile(),
                array_map(static fn (SolvedPuzzle $solve): string => $solve->puzzleId, $listed),
            );
    }

    #[LiveAction]
    public function prevMonth(): void
    {
        $this->clampYearMonth();
        assert($this->year !== null && $this->month !== null);

        $date = new DateTimeImmutable(sprintf('%04d-%02d-01', $this->year, $this->month));
        $date = $date->modify('-1 month');

        $this->year = (int) $date->format('Y');
        $this->month = (int) $date->format('m');
        $this->selectedDay = null;
        $this->limit = self::FIRST_ROWS;
    }

    #[LiveAction]
    public function nextMonth(): void
    {
        $this->clampYearMonth();
        assert($this->year !== null && $this->month !== null);

        $date = new DateTimeImmutable(sprintf('%04d-%02d-01', $this->year, $this->month));
        $date = $date->modify('+1 month');

        $this->year = (int) $date->format('Y');
        $this->month = (int) $date->format('m');
        $this->selectedDay = null;
        $this->limit = self::FIRST_ROWS;
    }

    #[LiveAction]
    public function selectDay(#[LiveArg] string $date): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return;
        }

        $this->selectedDay = $date;
    }

    #[LiveAction]
    public function clearSelection(): void
    {
        $this->selectedDay = null;
    }

    #[LiveAction]
    public function showMore(): void
    {
        $this->limit += self::PAGE_SIZE;
    }

    // Offered only for a list that fits (_show_more.html.twig)
    #[LiveAction]
    public function showAllRows(): void
    {
        $this->limit = max($this->limit, ShowAll::UP_TO);
    }

    /**
     * @return list<SolvedPuzzle>
     */
    public function getShownMonthSolves(): array
    {
        return array_slice($this->monthSolves, 0, $this->limit);
    }

    public function getShowMoreCount(): int
    {
        return min(self::PAGE_SIZE, max(0, count($this->monthSolves) - $this->limit));
    }

    /**
     * @return list<array{date: null|DateTimeImmutable, day: null|ActivityCalendarDay, inMonth: bool, isToday: bool, isSelected: bool, isInCurrentStreak: bool, isInLongestStreak: bool}>
     */
    public function getGridCells(): array
    {
        assert($this->year !== null && $this->month !== null);

        $firstOfMonth = new DateTimeImmutable(sprintf('%04d-%02d-01', $this->year, $this->month));
        $lastOfMonth = $firstOfMonth->modify('last day of this month');

        // ISO day-of-week: Mon=1..Sun=7, convert to leading blanks count (Mon-start week).
        $leading = ((int) $firstOfMonth->format('N')) - 1;

        $today = $this->viewersToday()->format('Y-m-d');
        $currentStreakSet = array_fill_keys($this->streak->currentStreakDates, true);
        $longestStreakSet = array_fill_keys($this->streak->longestStreakDates, true);

        $cells = [];

        for ($i = 0; $i < $leading; $i++) {
            $cells[] = [
                'date' => null,
                'day' => null,
                'inMonth' => false,
                'isToday' => false,
                'isSelected' => false,
                'isInCurrentStreak' => false,
                'isInLongestStreak' => false,
            ];
        }

        for ($day = $firstOfMonth; $day <= $lastOfMonth; $day = $day->modify('+1 day')) {
            $key = $day->format('Y-m-d');
            $cells[] = [
                'date' => $day,
                'day' => $this->daysByDate[$key] ?? null,
                'inMonth' => true,
                'isToday' => $key === $today,
                'isSelected' => $key === $this->selectedDay,
                'isInCurrentStreak' => isset($currentStreakSet[$key]),
                'isInLongestStreak' => isset($longestStreakSet[$key]),
            ];
        }

        // Pad trailing blanks so rows of 7 are complete (grid looks stable across months).
        while (count($cells) % 7 !== 0) {
            $cells[] = [
                'date' => null,
                'day' => null,
                'inMonth' => false,
                'isToday' => false,
                'isSelected' => false,
                'isInCurrentStreak' => false,
                'isInLongestStreak' => false,
            ];
        }

        return $cells;
    }

    public function isCurrentMonth(): bool
    {
        $now = $this->viewersToday();

        return $this->year === (int) $now->format('Y')
            && $this->month === (int) $now->format('m');
    }

    public function getMonthLabel(): string
    {
        return sprintf('%04d-%02d', $this->year, $this->month);
    }

    public function getDowMax(): int
    {
        $max = 0;
        foreach ($this->dowBuckets as $count) {
            $max = max($max, $count);
        }

        return $max;
    }

    public function hasActivityThisMonth(): bool
    {
        return $this->daysByDate !== [];
    }

    /**
     * The day it is where the viewer is: the marked day and the last month (docs/features/player-timezone.md)
     */
    private function viewersToday(): DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(HomeFeedReader::zoneOf($this->retrieveLoggedUserProfile->getProfile()));
    }

    private function clampYearMonth(): void
    {
        $now = $this->viewersToday();
        $currentYear = (int) $now->format('Y');
        $currentMonth = (int) $now->format('m');

        // A month still ahead of the viewer (a link from somebody farther east) is their last one, not the same month a year ago
        if ($this->year > $currentYear) {
            $this->month = $currentMonth;
        }

        if ($this->year === null || $this->year < 2015 || $this->year > $currentYear) {
            $this->year = $currentYear;
        }

        if ($this->month === null || $this->month < 1 || $this->month > 12) {
            $this->month = $currentMonth;
        }

        // Don't let future months through when combined with the current year.
        if ($this->year === $currentYear && $this->month > $currentMonth) {
            $this->month = $currentMonth;
        }
    }

    /**
     * Everything the player's lists have in this month, the newest first - also results that need verification and
     * unfinished ones, which only the list of a day shows
     *
     * @return list<SolvedPuzzle>
     */
    private function loadMonthResults(): array
    {
        assert($this->playerId !== null && $this->year !== null && $this->month !== null);

        $from = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $this->year, $this->month));
        $to = $from->modify('last day of this month')->setTime(23, 59, 59);

        $solo = $this->getPlayerSolvedPuzzles->soloByPlayerId($this->playerId, $from, $to);
        ['duo' => $duo, 'team' => $team] = $this->getPlayerSolvedPuzzles->groupByPlayerId($this->playerId, $from, $to);
        $results = [...$solo, ...$duo, ...$team];

        // A result known to its month only has no day: after the ones that have
        usort($results, static fn (SolvedPuzzle $a, SolvedPuzzle $b): int =>
            [$b->datePrecision === DatePrecision::Day, $b->finishedAt ?? $b->trackedAt, $b->trackedAt]
            <=> [$a->datePrecision === DatePrecision::Day, $a->finishedAt ?? $a->trackedAt, $a->trackedAt]);

        return $results;
    }

    /**
     * A result known to its month or year only stands on the first day of it in the database and belongs to no day
     * (docs/features/data-import/date-precision.md)
     *
     * @param list<SolvedPuzzle> $results
     * @return list<SolvedPuzzle>
     */
    private function resultsOfSelectedDay(array $results): array
    {
        if ($this->selectedDay === null) {
            return [];
        }

        return array_values(array_filter(
            $results,
            fn (SolvedPuzzle $result): bool => $result->datePrecision === DatePrecision::Day
                && $result->finishedAt?->format('Y-m-d') === $this->selectedDay,
        ));
    }

    /**
     * @param array<int, int> $hourBuckets
     */
    private function buildHourOfDayChart(array $hourBuckets): Chart
    {
        $labels = [];
        $data = [];

        for ($hour = 0; $hour < 24; $hour++) {
            $labels[] = sprintf('%02d', $hour);
            $data[] = $hourBuckets[$hour] ?? 0;
        }

        $chart = $this->chartBuilder->createChart(Chart::TYPE_BAR);
        $chart->setData([
            'labels' => $labels,
            'datasets' => [
                [
                    'data' => $data,
                    'backgroundColor' => ChartColour::OwnSoft->value,
                    'borderColor' => ChartColour::Own->value,
                    'borderWidth' => 1,
                    'borderRadius' => 2,
                ],
            ],
        ]);
        $chart->setOptions([
            'responsive' => true,
            'maintainAspectRatio' => false,
            'plugins' => [
                'legend' => [
                    'display' => false,
                ],
            ],
            'scales' => [
                'x' => [
                    'grid' => [
                        'display' => false,
                    ],
                ],
                'y' => [
                    'beginAtZero' => true,
                    'ticks' => [
                        'precision' => 0,
                    ],
                ],
            ],
        ]);

        return $chart;
    }
}
