<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetPopularPuzzles;
use SpeedPuzzling\Web\Query\GetPuzzleDifficulty;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Query\GetTags;
use SpeedPuzzling\Web\Query\PopularPuzzleVisibility;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Results\PopularAllTimeList;
use SpeedPuzzling\Web\Results\PopularAllTimePayload;
use SpeedPuzzling\Web\Results\PopularEventStrip;
use SpeedPuzzling\Web\Results\PopularMove;
use SpeedPuzzling\Web\Results\PopularPuzzle;
use SpeedPuzzling\Web\Results\PopularPuzzleChip;
use SpeedPuzzling\Web\Results\PopularPuzzlesList;
use SpeedPuzzling\Web\Results\PopularPuzzlesView;
use SpeedPuzzling\Web\Results\PopularRankingPayload;
use SpeedPuzzling\Web\Results\PopularStripPuzzle;
use SpeedPuzzling\Web\Results\PopularStrips;
use SpeedPuzzling\Web\Results\PopularStripsPayload;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Value\PopularChipKind;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PopularWindow;
use SpeedPuzzling\Web\Value\PuzzleSearchCriteria;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The puzzle database's "popular now" starting view (docs/features/puzzle-overview/popular-puzzles.md): the strips
 * on top (Trending, At events this week), then the week and month rankings with their "why" chips.
 *
 * Shared entries in `popular_puzzles_cache` (cache.app, Redis), fully hydrated, 2 hours (LIFETIME_SECONDS):
 * `popular_puzzles_v4_week`, `popular_puzzles_v4_month`, `popular_strips_v4`, All time's first page `initial_puzzles_v8`
 * and the starting view's count `puzzle_starting_count_v1`. `myspeedpuzzling:refresh-popular-puzzles` overwrites them
 * every 10 minutes by cron (lily.srv `5-59/10`; refresh(): compute, then save over the old value - readers always find
 * one), so a request never computes unless the cache is empty; a miss (cold Redis, first deploy) computes on the request
 * through CacheInterface::get(), whose lock keeps a burst to one computation.
 * Week and month never compute All time's list.
 *
 * Every server render passes the read-time guard: one statement over the cached puzzle ids, one over the cached events
 * and tags (PopularPuzzleVisibility) - a puzzle made secret or an event turned back into a draft after the entry was
 * built is gone from the next render. The strip and fallback thresholds apply after the guard. Trending never shows a
 * puzzle among the first rows of the default view (the week, or its thin-window fallback) - whichever window is shown:
 * the strips are the same in every window (a switch keeps them).
 *
 * Holds no state between calls (worker mode).
 */
readonly final class PopularPuzzles
{
    /** v2: the chip Rising became Trending (the enum case is in the payload); v3: the previous window's places (movement); v4: PuzzleOverview::$usualTimeSolo */
    public const string KEY_WEEK = 'popular_puzzles_v4_week';
    public const string KEY_MONTH = 'popular_puzzles_v4_month';
    /** v2: Trending + At events this week (v1 also held New in the catalogue and Most wanted); v3: the cards' baseline, the events' logo, place and day; v4: PuzzleOverview::$usualTimeSolo */
    public const string KEY_STRIPS = 'popular_strips_v4';
    /** v7: under the hard rule (v6 was PuzzleSearch's own, hide_until only); v8: PuzzleOverview::$usualTimeSolo */
    public const string KEY_ALL_TIME = 'initial_puzzles_v8';
    public const string KEY_STARTING_COUNT = 'puzzle_starting_count_v1';
    /**
     * Every entry's lifetime: 2 hours (Jan 2026-12-07), so a skipped cron run never makes a visitor compute - the 10-minute
     * refresh overwrites the entries long before; its Sentry cron monitor alerts on a stopped refresh in time
     */
    public const int LIFETIME_SECONDS = 7200;

    /** Rows kept per window - "Show more" appends from them */
    public const int TOP = 100;

    public const int STRIP_SIZE = 12;

    /** Trending with fewer cards is not shown */
    public const int STRIP_MIN_ITEMS = 4;

    /** The default view's rows shown first - what Trending does not repeat */
    public const int FIRST_ROWS = 10;

    public const int EVENTS_SHOWN = 6;
    public const int EVENT_PUZZLES_SHOWN = 3;

    /**
     * Trending cards kept: up to FIRST_ROWS of them may be the default view's first rows (a trending puzzle is often
     * among the most popular), and the read-time guard may drop some - STRIP_SIZE still shown after both
     */
    private const int STRIP_STORED = 32;
    private const int EVENTS_STORED = 8;
    private const int EVENT_PUZZLES_STORED = 8;

    public function __construct(
        private GetPopularPuzzles $getPopularPuzzles,
        private PopularPuzzleVisibility $visibility,
        private GetPuzzleOverview $getPuzzleOverview,
        private GetTags $getTags,
        private GetSellSwapListItems $getSellSwapListItems,
        private GetPuzzleDifficulty $getPuzzleDifficulty,
        private SearchPuzzle $searchPuzzle,
        private CacheInterface $popularPuzzlesCache,
        #[Autowire(service: 'popular_puzzles_cache')]
        private CacheItemPoolInterface $popularPuzzlesCachePool,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public static function cacheKey(PopularWindow $window): string
    {
        return match ($window) {
            PopularWindow::Week => self::KEY_WEEK,
            PopularWindow::Month => self::KEY_MONTH,
            PopularWindow::AllTime => throw new \LogicException('All time is the most-solved list (KEY_ALL_TIME), not a popular ranking.'),
        };
    }

    /**
     * The starting view. With no window picked: the week, or - while it ranks fewer than PopularWindow::THIN_BELOW
     * puzzles - the month, else All time (list null, `allTime` its most-solved rows). A picked window shows what it has,
     * empty included. The strips always come from the week; Trending skips the first rows of the default view whichever
     * window is shown (the strips are the same in every window). One read-time guard over the week, the picked window
     * and the strips; only a thin default view guards its wider windows again.
     */
    public function view(null|PopularWindow $chosen = null): PopularPuzzlesView
    {
        $strips = $this->stripsPayload();
        $rankings = [PopularWindow::Week->value => $this->rankingPayload(PopularWindow::Week)];

        if ($chosen === PopularWindow::Month) {
            $rankings[PopularWindow::Month->value] = $this->rankingPayload(PopularWindow::Month);
        }

        $allTime = $chosen === PopularWindow::AllTime ? $this->allTimePayload() : null;
        [$visibleIds, $visibleKeys] = $this->guard(array_values($rankings), $strips, $allTime);

        /** @var array<string, PopularPuzzlesList> $lists */
        $lists = array_map(fn (PopularRankingPayload $ranking): PopularPuzzlesList => $this->buildList($ranking, $visibleIds, $visibleKeys), $rankings);
        $allTimeList = $allTime === null ? null : $this->buildAllTime($allTime, $visibleIds, $visibleKeys);

        // The default view, after the guard: week -> month -> all time while thin
        $default = PopularWindow::Week;

        while ($default !== PopularWindow::AllTime && ($lists[$default->value] ??= $this->list($default))->count() < PopularWindow::THIN_BELOW) {
            $default = $default->wider() ?? PopularWindow::AllTime;
        }

        if ($default === PopularWindow::AllTime) {
            $allTimeList ??= $this->allTimeList();
            $firstRows = array_slice($allTimeList->puzzleIds(), 0, self::FIRST_ROWS);
        } else {
            $firstRows = array_map(static fn (PopularPuzzle $entry): string => $entry->puzzle->puzzleId, $lists[$default->value]->slice(0, self::FIRST_ROWS));
        }

        $shown = $chosen ?? $default;
        $stripsShown = $this->buildStrips($strips, $visibleIds, $visibleKeys, $firstRows);

        if ($shown === PopularWindow::AllTime) {
            return new PopularPuzzlesView($shown, $chosen !== null, null, $stripsShown, $allTimeList ?? $this->allTimeList());
        }

        return new PopularPuzzlesView($shown, $chosen !== null, $lists[$shown->value], $stripsShown);
    }

    /**
     * The starting view's count (the filters sheet's "Show N", All time's "Total found"): the puzzles All time lists
     */
    public function startingCount(): int
    {
        return $this->popularPuzzlesCache->get(self::KEY_STARTING_COUNT, function (ItemInterface $item): int {
            $item->expiresAfter(self::LIFETIME_SECONDS);

            return $this->computeStartingCount();
        });
    }

    /**
     * One window's ranking as it may be shown now (the load-more path: no strips)
     */
    public function list(PopularWindow $window): PopularPuzzlesList
    {
        $ranking = $this->rankingPayload($window);
        [$visibleIds, $visibleEvents] = $this->guard([$ranking], null);

        return $this->buildList($ranking, $visibleIds, $visibleEvents);
    }

    /**
     * The strips with no list rows to skip (the handler's tests, the canaries)
     */
    public function strips(): PopularStrips
    {
        $strips = $this->stripsPayload();

        return $this->buildStrips($strips, ...$this->guard([], $strips));
    }

    /**
     * Recomputes every entry and writes it over the old one (never deletes first - a reader always finds a value).
     *
     * @return array{payloads: array<string, float>, statements: array<string, float>, saved: bool}
     */
    public function refresh(): array
    {
        $now = $this->clock->now();
        $statements = new PopularPuzzlesTimings();
        $payloads = new PopularPuzzlesTimings();
        $saved = true;

        // Trending is read by the week's chips and by its strip - once
        $trending = $statements->measure('trending', fn (): array => $this->getPopularPuzzles->trending($now));

        foreach ([PopularWindow::Week, PopularWindow::Month] as $window) {
            $payload = $payloads->measure(self::cacheKey($window), fn (): PopularRankingPayload => $this->computeRanking($window, $now, $statements, $trending));
            $saved = $this->save(self::cacheKey($window), $payload) && $saved;
        }

        $payload = $payloads->measure(self::KEY_STRIPS, fn (): PopularStripsPayload => $this->computeStrips($now, $statements, $trending));
        $saved = $this->save(self::KEY_STRIPS, $payload) && $saved;

        $payload = $payloads->measure(self::KEY_ALL_TIME, fn (): PopularAllTimePayload => $this->computeAllTime($now, $statements));
        $saved = $this->save(self::KEY_ALL_TIME, $payload) && $saved;

        $count = $payloads->measure(self::KEY_STARTING_COUNT, fn (): int => $statements->measure('starting view: count', $this->computeStartingCount(...)));
        $saved = $this->save(self::KEY_STARTING_COUNT, $count) && $saved;

        return [
            'payloads' => $payloads->all(),
            'statements' => $statements->all(),
            'saved' => $saved,
        ];
    }

    /**
     * @param null|list<array{puzzle_id: string, players: int, players_before: int, lift: float, puzzle_name: string, manufacturer_id: null|string}> $trending
     */
    public function computeRanking(PopularWindow $window, DateTimeImmutable $now, PopularPuzzlesTimings $timings = new PopularPuzzlesTimings(), null|array $trending = null): PopularRankingPayload
    {
        $label = $window->value;
        $ranked = $timings->measure("{$label}: ranking", fn (): array => $this->getPopularPuzzles->ranking($window, $now, self::TOP));
        // The movement: the previous window of the same length, counted as it was then, visible as of now
        $previous = $timings->measure("{$label}: previous ranking", fn (): array => $this->getPopularPuzzles->ranking($window, $window->since($now), self::TOP, visibleAt: $now));

        $rows = array_map(static fn (array $row): array => [
            'puzzleId' => $row['puzzle_id'],
            'players' => (int) $row['players'],
            'results' => (int) $row['results'],
        ], $ranked);
        $puzzleIds = array_map(static fn (array $row): string => $row['puzzleId'], $rows);
        $playersOf = array_column($rows, 'players', 'puzzleId');

        $eventChips = [];
        $events = $timings->measure("{$label}: event chips", fn (): array => $this->getPopularPuzzles->eventsOfPuzzles($puzzleIds, $window, $now));

        foreach ($events as $puzzleId => $event) {
            // At least a third of the puzzle's players in the window came through the event
            if ((int) $event['players'] * 3 >= ($playersOf[$puzzleId] ?? PHP_INT_MAX)) {
                $eventChips[$puzzleId] = $event['event'];
            }
        }

        $otherChips = [];

        if ($window === PopularWindow::Week) {
            $trending ??= $timings->measure('trending', fn (): array => $this->getPopularPuzzles->trending($now));

            foreach ($trending as $row) {
                $otherChips[$row['puzzle_id']] = (int) $row['players_before'] === 0 ? PopularChipKind::NewThisWeek : PopularChipKind::Trending;
            }
        }

        $since = $window->since($now);

        foreach ($ranked as $row) {
            if (isset($otherChips[$row['puzzle_id']]) === false && $row['approved_at'] !== null && new DateTimeImmutable($row['approved_at']) >= $since) {
                $otherChips[$row['puzzle_id']] = PopularChipKind::New;
            }
        }

        $otherChips = array_intersect_key($otherChips, $playersOf);
        [$overviews, $tags, $offerCounts, $difficultyData] = $this->hydrate($puzzleIds, $timings, $label, withListData: true);

        // Only the ranking's own puzzles - the payload names nothing else
        $previousRanks = [];

        foreach ($previous as $index => $row) {
            if (isset($playersOf[$row['puzzle_id']])) {
                $previousRanks[$row['puzzle_id']] = $index + 1;
            }
        }

        return new PopularRankingPayload(
            window: $window,
            computedAt: $now,
            rows: array_values(array_filter($rows, static fn (array $row): bool => isset($overviews[$row['puzzleId']]))),
            overviews: $overviews,
            eventChips: $eventChips,
            otherChips: $otherChips,
            tags: $tags,
            offerCounts: $offerCounts,
            difficultyData: $difficultyData,
            previousRanks: $previousRanks,
        );
    }

    /**
     * @param null|list<array{puzzle_id: string, players: int, players_before: int, lift: float, puzzle_name: string, manufacturer_id: null|string}> $trending
     */
    public function computeStrips(DateTimeImmutable $now, PopularPuzzlesTimings $timings = new PopularPuzzlesTimings(), null|array $trending = null): PopularStripsPayload
    {
        $trending ??= $timings->measure('trending', fn (): array => $this->getPopularPuzzles->trending($now));
        $eventRows = $timings->measure('strips: events this week', fn (): array => $this->getPopularPuzzles->eventsThisWeek($now, self::EVENTS_STORED, self::EVENT_PUZZLES_STORED));

        // Identical puzzles of one brand (advent calendars: 24 boxes, one name) trend together - one card for them
        $trendingCards = [];
        $seen = [];

        foreach ($trending as $row) {
            $sameness = ($row['manufacturer_id'] ?? '') . "\0" . $row['puzzle_name'];

            if (isset($seen[$sameness])) {
                continue;
            }

            $seen[$sameness] = true;
            $trendingCards[] = [
                'puzzleId' => $row['puzzle_id'],
                'players' => (int) $row['players'],
                'kind' => (int) $row['players_before'] === 0 ? PopularChipKind::NewThisWeek : PopularChipKind::Trending,
                'before' => (int) $row['players_before'],
            ];

            if (count($trendingCards) >= self::STRIP_STORED) {
                break;
            }
        }

        $events = [];

        foreach ($eventRows as $row) {
            $event = GetPopularPuzzles::eventFromRow($row);
            $events[$event->key()] ??= ['event' => $event, 'players' => (int) $row['event_players'], 'puzzles' => []];
            $events[$event->key()]['puzzles'][] = ['puzzleId' => $row['puzzle_id'], 'players' => (int) $row['puzzle_players']];
        }

        $puzzleIds = [
            ...array_column($trendingCards, 'puzzleId'),
            ...array_merge(...array_map(static fn (array $event): array => array_column($event['puzzles'], 'puzzleId'), array_values($events))),
        ];
        [$overviews] = $this->hydrate(array_values(array_unique($puzzleIds)), $timings, 'strips', withListData: false);

        return new PopularStripsPayload(
            computedAt: $now,
            trending: $trendingCards,
            events: array_values($events),
            overviews: $overviews,
        );
    }

    /**
     * All time's first page on the starting view: the most solved puzzles under the hard rule (SearchPuzzle
     * `startingView`, the same statement as its "Show more" pages)
     */
    public function computeAllTime(DateTimeImmutable $now, PopularPuzzlesTimings $timings = new PopularPuzzlesTimings()): PopularAllTimePayload
    {
        $puzzles = $timings->measure('all time: puzzles', fn (): array => $this->searchPuzzle->byUserInput(
            null,
            null,
            PiecesRange::any(),
            null,
            PuzzleSearchCriteria::MOST_SOLVED,
            offset: 0,
            limit: PuzzleSearchCriteria::PAGE_SIZE,
            startingView: true,
        ));
        $puzzleIds = array_map(static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId, $puzzles);

        return new PopularAllTimePayload(
            computedAt: $now,
            puzzles: $puzzles,
            tags: $puzzleIds === [] ? [] : $timings->measure('all time: tags', fn (): array => $this->getTags->allGroupedPerPuzzle($puzzleIds)),
            offerCounts: $puzzleIds === [] ? [] : $timings->measure('all time: offer counts', fn (): array => $this->getSellSwapListItems->countByPuzzleIds($puzzleIds)),
            difficultyData: $puzzleIds === [] ? [] : $timings->measure('all time: difficulty', fn (): array => $this->getPuzzleDifficulty->forPuzzleList($puzzleIds)),
        );
    }

    private function computeStartingCount(): int
    {
        return $this->searchPuzzle->countByUserInput(null, null, PiecesRange::any(), null, startingView: true);
    }

    /**
     * All time's first page as it may be shown now (its own guard)
     */
    private function allTimeList(): PopularAllTimeList
    {
        $allTime = $this->allTimePayload();

        return $this->buildAllTime($allTime, ...$this->guard([], null, $allTime));
    }

    private function allTimePayload(): PopularAllTimePayload
    {
        return $this->popularPuzzlesCache->get(self::KEY_ALL_TIME, function (ItemInterface $item): PopularAllTimePayload {
            $item->expiresAfter(self::LIFETIME_SECONDS);

            return $this->computeAllTime($this->clock->now());
        });
    }

    private function rankingPayload(PopularWindow $window): PopularRankingPayload
    {
        // A versioned key holds one shape (a new shape = a new key)
        return $this->popularPuzzlesCache->get(self::cacheKey($window), function (ItemInterface $item) use ($window): PopularRankingPayload {
            $item->expiresAfter(self::LIFETIME_SECONDS);

            return $this->computeRanking($window, $this->clock->now());
        });
    }

    private function stripsPayload(): PopularStripsPayload
    {
        return $this->popularPuzzlesCache->get(self::KEY_STRIPS, function (ItemInterface $item): PopularStripsPayload {
            $item->expiresAfter(self::LIFETIME_SECONDS);

            return $this->computeStrips($this->clock->now());
        });
    }

    private function save(string $key, PopularRankingPayload|PopularStripsPayload|PopularAllTimePayload|int $payload): bool
    {
        $item = $this->popularPuzzlesCachePool->getItem($key);
        $item->set($payload);
        $item->expiresAfter(self::LIFETIME_SECONDS);

        if ($this->popularPuzzlesCachePool->save($item)) {
            return true;
        }

        // The old value stays until it expires, then a request computes it - a person should look at the cache
        $this->logger->warning('Popular puzzles: the refreshed entry could not be saved', ['key' => $key]);

        return false;
    }

    /**
     * The read-time guard: one statement over every puzzle id, one over every event and tag of the payloads
     *
     * @param list<PopularRankingPayload> $rankings
     * @return array{array<string, true>, array<string, true>} visible puzzle ids, visible event + tag keys
     */
    private function guard(array $rankings, null|PopularStripsPayload $strips, null|PopularAllTimePayload $allTime = null): array
    {
        $puzzleIds = [...$strips?->puzzleIds() ?? [], ...$allTime?->puzzleIds() ?? []];
        $events = $strips?->eventsNamed() ?? [];
        $tagIds = PopularPuzzleVisibility::tagIdsOf($allTime->tags ?? []);

        foreach ($rankings as $ranking) {
            $puzzleIds = [...$puzzleIds, ...$ranking->puzzleIds()];
            $events = [...$events, ...$ranking->events()];
            $tagIds = [...$tagIds, ...PopularPuzzleVisibility::tagIdsOf($ranking->tags)];
        }

        return [
            $this->visibility->visiblePuzzleIds($puzzleIds),
            $this->visibility->visibleEvents($events, $tagIds),
        ];
    }

    /**
     * @param array<string, true> $visibleIds
     * @param array<string, true> $visibleKeys
     */
    private function buildAllTime(PopularAllTimePayload $allTime, array $visibleIds, array $visibleKeys): PopularAllTimeList
    {
        return new PopularAllTimeList(
            puzzles: array_values(array_filter($allTime->puzzles, static fn (PuzzleOverview $puzzle): bool => isset($visibleIds[$puzzle->puzzleId]))),
            tags: PopularPuzzleVisibility::namedTags(array_intersect_key($allTime->tags, $visibleIds), $visibleKeys),
            offerCounts: array_intersect_key($allTime->offerCounts, $visibleIds),
            difficultyData: array_intersect_key($allTime->difficultyData, $visibleIds),
        );
    }

    /**
     * @param array<string, true> $visibleIds
     * @param array<string, true> $visibleEvents
     */
    private function buildList(PopularRankingPayload $ranking, array $visibleIds, array $visibleEvents): PopularPuzzlesList
    {
        $entries = [];

        foreach ($ranking->rows as $row) {
            $puzzleId = $row['puzzleId'];
            $overview = $ranking->overviews[$puzzleId] ?? null;

            if ($overview === null || isset($visibleIds[$puzzleId]) === false) {
                continue;
            }

            $event = $ranking->eventChips[$puzzleId] ?? null;
            $other = $ranking->otherChips[$puzzleId] ?? null;

            $chip = match (true) {
                $event !== null && isset($visibleEvents[$event->key()]) => new PopularPuzzleChip(PopularChipKind::Event, $event),
                $other !== null => new PopularPuzzleChip($other),
                default => null,
            };

            $rank = count($entries) + 1;
            $entries[] = new PopularPuzzle(
                $overview,
                $row['players'],
                $row['results'],
                $chip,
                rank: $rank,
                move: PopularMove::between($rank, $ranking->previousRanks[$puzzleId] ?? null, $ranking->window),
            );
        }

        return new PopularPuzzlesList(
            window: $ranking->window,
            computedAt: $ranking->computedAt,
            entries: $entries,
            tags: PopularPuzzleVisibility::namedTags(array_intersect_key($ranking->tags, $visibleIds), $visibleEvents),
            offerCounts: array_intersect_key($ranking->offerCounts, $visibleIds),
            difficultyData: array_intersect_key($ranking->difficultyData, $visibleIds),
        );
    }

    /**
     * @param array<string, true> $visibleIds
     * @param array<string, true> $visibleEvents
     * @param list<string> $firstRows the default view's first rows - Trending does not repeat them
     */
    private function buildStrips(PopularStripsPayload $strips, array $visibleIds, array $visibleEvents, array $firstRows = []): PopularStrips
    {
        /**
         * @param list<array{puzzleId: string, players: int, kind?: PopularChipKind, before?: int}> $items
         * @param array<string, true> $skip
         * @return list<PopularStripPuzzle>
         */
        $cards = static function (array $items, int $size, array $skip = []) use ($strips, $visibleIds): array {
            $cards = [];

            foreach ($items as $item) {
                $overview = $strips->overviews[$item['puzzleId']] ?? null;

                if ($overview === null || isset($visibleIds[$item['puzzleId']]) === false || isset($skip[$item['puzzleId']])) {
                    continue;
                }

                $cards[] = new PopularStripPuzzle($overview, $item['players'], $item['kind'] ?? null, $item['before'] ?? null);

                if (count($cards) >= $size) {
                    break;
                }
            }

            return $cards;
        };

        $trending = $cards($strips->trending, self::STRIP_SIZE, array_fill_keys($firstRows, true));
        $events = [];

        foreach ($strips->events as $event) {
            if (isset($visibleEvents[$event['event']->key()]) === false) {
                continue;
            }

            $puzzles = $cards($event['puzzles'], self::EVENT_PUZZLES_SHOWN);

            if ($puzzles !== []) {
                $events[] = new PopularEventStrip($event['event'], $event['players'], $puzzles);
            }

            if (count($events) >= self::EVENTS_SHOWN) {
                break;
            }
        }

        return new PopularStrips(
            trending: count($trending) >= self::STRIP_MIN_ITEMS ? $trending : [],
            eventsThisWeek: $events,
        );
    }

    /**
     * @param list<string> $puzzleIds
     * @return array{array<string, PuzzleOverview>, array<string, array<\SpeedPuzzling\Web\Results\PuzzleTag>>, array<string, int>, array<string, \SpeedPuzzling\Web\Results\PuzzleDifficultyResult>}
     */
    private function hydrate(array $puzzleIds, PopularPuzzlesTimings $timings, string $label, bool $withListData): array
    {
        if ($puzzleIds === []) {
            return [[], [], [], []];
        }

        $overviews = $timings->measure("{$label}: puzzles", fn (): array => $this->getPuzzleOverview->byIds($puzzleIds));

        if ($withListData === false) {
            return [$overviews, [], [], []];
        }

        return [
            $overviews,
            $timings->measure("{$label}: tags", fn (): array => $this->getTags->allGroupedPerPuzzle($puzzleIds)),
            $timings->measure("{$label}: offer counts", fn (): array => $this->getSellSwapListItems->countByPuzzleIds($puzzleIds)),
            $timings->measure("{$label}: difficulty", fn (): array => $this->getPuzzleDifficulty->forPuzzleList($puzzleIds)),
        ];
    }
}
