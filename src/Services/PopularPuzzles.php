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
use SpeedPuzzling\Web\Results\PopularEvent;
use SpeedPuzzling\Web\Results\PopularEventStrip;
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
use SpeedPuzzling\Web\Value\PopularWindow;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The puzzle database's "popular now" starting view (docs/features/puzzle-overview/popular-puzzles.md): the week and
 * month rankings with their "why" chips, and the strips (At events this week, Rising, New in the catalogue, Most
 * wanted).
 *
 * Three shared entries in `popular_puzzles_cache` (cache.app, Redis), fully hydrated, 30 minutes:
 * `popular_puzzles_v1_week`, `popular_puzzles_v1_month`, `popular_strips_v1`. `myspeedpuzzling:refresh-popular-puzzles`
 * overwrites them every 10 minutes (refresh(): compute, then save over the old value - readers always find one); a miss
 * (cold Redis, first deploy) computes on the request through CacheInterface::get(), whose lock keeps a burst to one
 * computation.
 *
 * Every read passes the read-time guard: one statement over the cached puzzle ids, one over the cached events
 * (PopularPuzzleVisibility) - a puzzle made secret or an event turned back into a draft after the entry was built is
 * gone at once. The strip and fallback thresholds apply after the guard.
 *
 * Holds no state between calls (worker mode).
 */
readonly final class PopularPuzzles
{
    public const string KEY_WEEK = 'popular_puzzles_v1_week';
    public const string KEY_MONTH = 'popular_puzzles_v1_month';
    public const string KEY_STRIPS = 'popular_strips_v1';
    public const int LIFETIME_SECONDS = 1800;

    /** Rows kept per window - "Show more" appends from them */
    public const int TOP = 100;

    public const int STRIP_SIZE = 12;

    /** A puzzle strip with fewer items is not shown */
    public const int STRIP_MIN_ITEMS = 4;

    public const int EVENTS_SHOWN = 6;
    public const int EVENT_PUZZLES_SHOWN = 4;

    /** Kept beyond what is shown, so the read-time guard dropping one still fills a strip */
    private const int STRIP_STORED = 16;
    private const int EVENTS_STORED = 8;
    private const int EVENT_PUZZLES_STORED = 8;

    public function __construct(
        private GetPopularPuzzles $getPopularPuzzles,
        private PopularPuzzleVisibility $visibility,
        private GetPuzzleOverview $getPuzzleOverview,
        private GetTags $getTags,
        private GetSellSwapListItems $getSellSwapListItems,
        private GetPuzzleDifficulty $getPuzzleDifficulty,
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
            PopularWindow::AllTime => throw new \LogicException('All time is the most-solved list (initial_puzzles_v6), not a popular ranking.'),
        };
    }

    /**
     * The starting view. With no window picked: the week, or - while it ranks fewer than PopularWindow::THIN_BELOW
     * puzzles - the month, else All time (list null: the existing most-solved list). A picked window shows what it has,
     * empty included. Strips always come from the week.
     */
    public function view(null|PopularWindow $chosen = null): PopularPuzzlesView
    {
        $strips = $this->stripsPayload();
        $window = $chosen ?? PopularWindow::Week;

        if ($window === PopularWindow::AllTime) {
            $visible = $this->guard([], $strips);

            return new PopularPuzzlesView($window, $chosen !== null, null, $this->buildStrips($strips, ...$visible));
        }

        $ranking = $this->rankingPayload($window);
        [$visibleIds, $visibleEvents] = $this->guard([$ranking], $strips);
        $list = $this->buildList($ranking, $visibleIds, $visibleEvents);
        $builtStrips = $this->buildStrips($strips, $visibleIds, $visibleEvents);

        if ($chosen !== null) {
            return new PopularPuzzlesView($window, true, $list, $builtStrips);
        }

        // The thin-window fallback, after the guard: week -> month -> all time
        while ($list->count() < PopularWindow::THIN_BELOW) {
            $window = $window->wider();

            if ($window === null || $window === PopularWindow::AllTime) {
                return new PopularPuzzlesView(PopularWindow::AllTime, false, null, $builtStrips);
            }

            $ranking = $this->rankingPayload($window);
            [$visibleIds, $visibleEvents] = $this->guard([$ranking], null);
            $list = $this->buildList($ranking, $visibleIds, $visibleEvents);
        }

        return new PopularPuzzlesView($window, false, $list, $builtStrips);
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

        // Rising is read by the week's chips and by its strip - once
        $rising = $statements->measure('rising', fn (): array => $this->getPopularPuzzles->rising($now));

        foreach ([PopularWindow::Week, PopularWindow::Month] as $window) {
            $payload = $payloads->measure(self::cacheKey($window), fn (): PopularRankingPayload => $this->computeRanking($window, $now, $statements, $rising));
            $saved = $this->save(self::cacheKey($window), $payload) && $saved;
        }

        $payload = $payloads->measure(self::KEY_STRIPS, fn (): PopularStripsPayload => $this->computeStrips($now, $statements, $rising));
        $saved = $this->save(self::KEY_STRIPS, $payload) && $saved;

        return [
            'payloads' => $payloads->all(),
            'statements' => $statements->all(),
            'saved' => $saved,
        ];
    }

    /**
     * @param null|list<array{puzzle_id: string, players: int, players_before: int, lift: float, puzzle_name: string, manufacturer_id: null|string}> $rising
     */
    public function computeRanking(PopularWindow $window, DateTimeImmutable $now, PopularPuzzlesTimings $timings = new PopularPuzzlesTimings(), null|array $rising = null): PopularRankingPayload
    {
        $label = $window->value;
        $ranked = $timings->measure("{$label}: ranking", fn (): array => $this->getPopularPuzzles->ranking($window, $now, self::TOP));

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
            $rising ??= $timings->measure('rising', fn (): array => $this->getPopularPuzzles->rising($now));

            foreach ($rising as $row) {
                $otherChips[$row['puzzle_id']] = (int) $row['players_before'] === 0 ? PopularChipKind::NewThisWeek : PopularChipKind::Rising;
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
        );
    }

    /**
     * @param null|list<array{puzzle_id: string, players: int, players_before: int, lift: float, puzzle_name: string, manufacturer_id: null|string}> $rising
     */
    public function computeStrips(DateTimeImmutable $now, PopularPuzzlesTimings $timings = new PopularPuzzlesTimings(), null|array $rising = null): PopularStripsPayload
    {
        $eventRows = $timings->measure('strips: events this week', fn (): array => $this->getPopularPuzzles->eventsThisWeek($now, self::EVENTS_STORED, self::EVENT_PUZZLES_STORED));
        $rising ??= $timings->measure('rising', fn (): array => $this->getPopularPuzzles->rising($now));
        $newInCatalogue = $timings->measure('strips: new in the catalogue', fn (): array => $this->getPopularPuzzles->newInCatalogue($now, self::STRIP_STORED));
        $mostWanted = $timings->measure('strips: most wanted', fn (): array => $this->getPopularPuzzles->mostWanted($now, self::STRIP_STORED));

        $events = [];

        foreach ($eventRows as $row) {
            $event = GetPopularPuzzles::eventFromRow($row);
            $events[$event->key()] ??= ['event' => $event, 'players' => (int) $row['event_players'], 'puzzles' => []];
            $events[$event->key()]['puzzles'][] = ['puzzleId' => $row['puzzle_id'], 'players' => (int) $row['puzzle_players']];
        }

        // Identical puzzles of one brand (advent calendars: 24 boxes, one name) rise together - one card for them
        $risingCards = [];
        $seen = [];

        foreach ($rising as $row) {
            $sameness = ($row['manufacturer_id'] ?? '') . "\0" . $row['puzzle_name'];

            if (isset($seen[$sameness])) {
                continue;
            }

            $seen[$sameness] = true;
            $risingCards[] = [
                'puzzleId' => $row['puzzle_id'],
                'players' => (int) $row['players'],
                'kind' => (int) $row['players_before'] === 0 ? PopularChipKind::NewThisWeek : PopularChipKind::Rising,
            ];

            if (count($risingCards) >= self::STRIP_STORED) {
                break;
            }
        }

        $plain = static fn (array $row): array => ['puzzleId' => $row['puzzle_id'], 'players' => (int) $row['players']];
        $newCards = array_map($plain, $newInCatalogue);
        $wantedCards = array_map($plain, $mostWanted);

        $puzzleIds = [
            ...array_merge(...array_map(static fn (array $event): array => array_column($event['puzzles'], 'puzzleId'), array_values($events))),
            ...array_column($risingCards, 'puzzleId'),
            ...array_column($newCards, 'puzzleId'),
            ...array_column($wantedCards, 'puzzleId'),
        ];
        [$overviews] = $this->hydrate(array_values(array_unique($puzzleIds)), $timings, 'strips', withListData: false);

        return new PopularStripsPayload(
            computedAt: $now,
            events: array_values($events),
            rising: $risingCards,
            newInCatalogue: $newCards,
            mostWanted: $wantedCards,
            overviews: $overviews,
        );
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

    private function save(string $key, PopularRankingPayload|PopularStripsPayload $payload): bool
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
     * The read-time guard: one statement over every puzzle id, one over every event of the payloads
     *
     * @param list<PopularRankingPayload> $rankings
     * @return array{array<string, true>, array<string, true>}
     */
    private function guard(array $rankings, null|PopularStripsPayload $strips): array
    {
        $puzzleIds = $strips?->puzzleIds() ?? [];
        $events = $strips?->eventsNamed() ?? [];

        foreach ($rankings as $ranking) {
            $puzzleIds = [...$puzzleIds, ...$ranking->puzzleIds()];
            $events = [...$events, ...$ranking->events()];
        }

        return [
            $this->visibility->visiblePuzzleIds($puzzleIds),
            $this->visibility->visibleEvents($events),
        ];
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

            $entries[] = new PopularPuzzle($overview, $row['players'], $row['results'], $chip);
        }

        return new PopularPuzzlesList(
            window: $ranking->window,
            computedAt: $ranking->computedAt,
            entries: $entries,
            tags: array_intersect_key($ranking->tags, $visibleIds),
            offerCounts: array_intersect_key($ranking->offerCounts, $visibleIds),
            difficultyData: array_intersect_key($ranking->difficultyData, $visibleIds),
        );
    }

    /**
     * @param array<string, true> $visibleIds
     * @param array<string, true> $visibleEvents
     */
    private function buildStrips(PopularStripsPayload $strips, array $visibleIds, array $visibleEvents): PopularStrips
    {
        $card = static function (array $item, PopularStripsPayload $strips, array $visibleIds): null|PopularStripPuzzle {
            /** @var array{puzzleId: string, players: int, kind?: PopularChipKind} $item */
            $overview = $strips->overviews[$item['puzzleId']] ?? null;

            if ($overview === null || isset($visibleIds[$item['puzzleId']]) === false) {
                return null;
            }

            return new PopularStripPuzzle($overview, $item['players'], $item['kind'] ?? null);
        };

        /**
         * @param list<array{puzzleId: string, players: int, kind?: PopularChipKind}> $items
         * @return list<PopularStripPuzzle>
         */
        $strip = static function (array $items, int $size, int $minimum) use ($card, $strips, $visibleIds): array {
            $cards = array_slice(array_values(array_filter(array_map(
                static fn (array $item): null|PopularStripPuzzle => $card($item, $strips, $visibleIds),
                $items,
            ))), 0, $size);

            return count($cards) >= $minimum ? $cards : [];
        };

        $events = [];

        foreach ($strips->events as $event) {
            if (isset($visibleEvents[$event['event']->key()]) === false) {
                continue;
            }

            $puzzles = $strip($event['puzzles'], self::EVENT_PUZZLES_SHOWN, 1);

            if ($puzzles !== []) {
                $events[] = new PopularEventStrip($event['event'], $event['players'], $puzzles);
            }

            if (count($events) >= self::EVENTS_SHOWN) {
                break;
            }
        }

        return new PopularStrips(
            eventsThisWeek: $events,
            rising: $strip($strips->rising, self::STRIP_SIZE, self::STRIP_MIN_ITEMS),
            newInCatalogue: $strip($strips->newInCatalogue, self::STRIP_SIZE, self::STRIP_MIN_ITEMS),
            mostWanted: $strip($strips->mostWanted, self::STRIP_SIZE, self::STRIP_MIN_ITEMS),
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
