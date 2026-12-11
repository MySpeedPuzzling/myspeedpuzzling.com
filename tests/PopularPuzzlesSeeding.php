<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Cache\CacheItemPoolInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\PopularPuzzles;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;

/**
 * Made-up puzzles, players and results for the puzzle database's "popular now" view
 * (docs/features/puzzle-overview/popular-puzzles.md) - plain SQL, DAMA rolls it back with the test.
 *
 * The popular entries live in `popular_puzzles_cache` (cache.app: a filesystem pool in tests, it outlives a test and
 * expires on real time) - All time's first page and the starting view's count included - a test clears them first and
 * last (clearPopularCache()), so no entry built from another test's rolled-back rows is ever read. quietFixtures() takes
 * every fixture result out of the windows, so only what a test seeds is ranked.
 */
trait PopularPuzzlesSeeding
{
    protected static function clearPopularCache(): void
    {
        /** @var CacheItemPoolInterface $pool */
        $pool = self::getContainer()->get('popular_puzzles_cache');
        $pool->deleteItems([PopularPuzzles::KEY_WEEK, PopularPuzzles::KEY_MONTH, PopularPuzzles::KEY_STRIPS, PopularPuzzles::KEY_ALL_TIME, PopularPuzzles::KEY_STARTING_COUNT]);
    }

    /**
     * Every fixture result suspicious (not counted) - the windows hold only seeded rows
     */
    protected static function quietFixtures(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE puzzle_solving_time SET suspicious = true');
    }

    /**
     * @return list<string> ids of $count new players
     */
    protected static function seedPopularPlayers(int $count): array
    {
        $database = self::getContainer()->get(Connection::class);
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $id = Uuid::uuid7()->toString();
            $database->executeStatement(
                'INSERT INTO player (id, code, name, country, is_private, registered_at) VALUES (:id, :code, :name, :country, false, :registeredAt)',
                [
                    'id' => $id,
                    'code' => 'pop' . substr(str_replace('-', '', $id), -12),
                    'name' => 'Popular Puzzler ' . substr($id, -6),
                    'country' => 'cz',
                    'registeredAt' => TestClock::now()->modify('-1 year')->format('Y-m-d H:i:s'),
                ],
            );
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * A puzzle on All time's first page: the most solved of all time ($solvedTimes in puzzle_statistics - more than any
     * fixture's)
     */
    protected static function seedAllTimeSolvedCount(string $puzzleId, int $solvedTimes = 100000): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO puzzle_statistics (puzzle_id, solved_times_count) VALUES (:id, :count)',
            ['id' => $puzzleId, 'count' => $solvedTimes],
        );
    }

    /**
     * @param string $approvedAgo relative to the test clock, e.g. '-100 days'
     */
    protected static function seedPopularPuzzle(
        string $name,
        bool $approved = true,
        string $approvedAgo = '-100 days',
        null|string $hideUntil = null,
        null|string $hideImageUntil = null,
        string $manufacturerId = ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
    ): string {
        $id = Uuid::uuid7()->toString();
        $approvedAt = TestClock::now()->modify($approvedAgo)->format('Y-m-d H:i:s');

        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO puzzle (id, pieces_count, name, approved, manufacturer_id, is_available, added_at, approved_at, hide_until, hide_image_until)
             VALUES (:id, 1000, :name, :approved, :manufacturerId, true, :approvedAt, :approvedAt, :hideUntil, :hideImageUntil)',
            [
                'id' => $id,
                'name' => $name,
                'approved' => $approved,
                'manufacturerId' => $manufacturerId,
                'approvedAt' => $approvedAt,
                'hideUntil' => $hideUntil !== null ? TestClock::now()->modify($hideUntil)->format('Y-m-d H:i:s') : null,
                'hideImageUntil' => $hideImageUntil !== null ? TestClock::now()->modify($hideImageUntil)->format('Y-m-d H:i:s') : null,
            ],
            ['approved' => ParameterType::BOOLEAN],
        );

        return $id;
    }

    /**
     * One counted result per player (null = an imported result without a player)
     *
     * @param list<null|string> $playerIds
     * @param string $trackedAgo when it was entered, relative to the test clock
     * @param null|string $finishedAgo when it was solved (null = finished_at NULL, the entry moment counts)
     */
    protected static function seedPopularResults(
        string $puzzleId,
        array $playerIds,
        string $trackedAgo = '-2 days',
        null|string $finishedAgo = '-2 days',
        bool $suspicious = false,
        null|int $piecesPlaced = null,
        null|string $competitionId = null,
        null|string $seriesId = null,
    ): void {
        $database = self::getContainer()->get(Connection::class);

        foreach ($playerIds as $playerId) {
            $database->executeStatement(
                'INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, puzzling_type, puzzlers_count, suspicious, pieces_placed, competition_id, competition_series_id)
                 VALUES (:id, :playerId, :puzzleId, :seconds, :trackedAt, :finishedAt, true, false, \'solo\', 1, :suspicious, :piecesPlaced, :competitionId, :seriesId)',
                [
                    'id' => Uuid::uuid7()->toString(),
                    'playerId' => $playerId,
                    'puzzleId' => $puzzleId,
                    'seconds' => $piecesPlaced === null ? 3600 : null,
                    'trackedAt' => TestClock::now()->modify($trackedAgo)->format('Y-m-d H:i:s'),
                    'finishedAt' => $finishedAgo !== null ? TestClock::now()->modify($finishedAgo)->format('Y-m-d H:i:s') : null,
                    'suspicious' => $suspicious,
                    'piecesPlaced' => $piecesPlaced,
                    'competitionId' => $competitionId,
                    'seriesId' => $seriesId,
                ],
                ['suspicious' => ParameterType::BOOLEAN, 'seconds' => ParameterType::INTEGER, 'piecesPlaced' => ParameterType::INTEGER],
            );
        }
    }

    /**
     * A public (approved, published) standalone event - or an edition of $seriesId - dated $day (relative to the test
     * clock; null = undated)
     */
    protected static function seedPopularEvent(string $name, bool $draft = false, null|string $day = '-2 days', null|string $seriesId = null): string
    {
        $id = Uuid::uuid7()->toString();

        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO competition (id, name, slug, approved_at, is_draft, date_from, date_to, series_id) VALUES (:id, :name, :slug, :approvedAt, :draft, :day, :day, :seriesId)',
            [
                'id' => $id,
                'name' => $name,
                'slug' => 'popular-' . substr(str_replace('-', '', $id), -12),
                'approvedAt' => TestClock::now()->modify('-60 days')->format('Y-m-d H:i:s'),
                'draft' => $draft,
                'day' => $day !== null ? TestClock::now()->modify($day)->format('Y-m-d') : null,
                'seriesId' => $seriesId,
            ],
            ['draft' => ParameterType::BOOLEAN],
        );

        return $id;
    }

    /**
     * A public (approved) series - its results come as series picks (seedPopularResults' $seriesId)
     */
    protected static function seedPopularSeries(string $name): string
    {
        $id = Uuid::uuid7()->toString();

        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO competition_series (id, name, slug, is_online, created_at, approved_at) VALUES (:id, :name, :slug, true, :approvedAt, :approvedAt)',
            [
                'id' => $id,
                'name' => $name,
                'slug' => 'popular-series-' . substr(str_replace('-', '', $id), -12),
                'approvedAt' => TestClock::now()->modify('-60 days')->format('Y-m-d H:i:s'),
            ],
        );

        return $id;
    }

    /**
     * A round of $competitionId holding $puzzleId (a plain round; the caller changes what it tests)
     */
    protected static function seedPopularRoundPuzzle(string $competitionId, string $puzzleId, string $startsAgo = '-2 days'): string
    {
        $database = self::getContainer()->get(Connection::class);
        $roundId = Uuid::uuid7()->toString();
        $roundPuzzleId = Uuid::uuid7()->toString();

        $database->executeStatement(
            'INSERT INTO competition_round (id, name, starts_at, competition_id, minutes_limit) VALUES (:id, :name, :startsAt, :competitionId, 60)',
            [
                'id' => $roundId,
                'name' => 'Round ' . substr($roundId, -6),
                'startsAt' => TestClock::now()->modify($startsAgo)->format('Y-m-d H:i:s'),
                'competitionId' => $competitionId,
            ],
        );
        $database->executeStatement(
            'INSERT INTO competition_round_puzzle (id, round_id, puzzle_id) VALUES (:id, :roundId, :puzzleId)',
            ['id' => $roundPuzzleId, 'roundId' => $roundId, 'puzzleId' => $puzzleId],
        );

        return $roundPuzzleId;
    }

    /**
     * A busy week for the rendered starting view: $count puzzles approved 3 days ago, puzzle $i solved this week by
     * 10 + $count - $i players (all through one public event, so each has its event chip; the first ranks first; every
     * one Trending - 10 players and more, nobody before). Trending never repeats the default view's first 10 rows, so its
     * cards are the week's rows after the 10th (the default 14 = 4 cards, the strip's minimum).
     *
     * @return array{puzzles: list<string>, eventId: string, eventName: string}
     */
    protected static function seedPopularWeek(int $count = 14, string $namePrefix = 'Popular Week Puzzle'): array
    {
        $eventName = 'Popular Week Open';
        $eventId = self::seedPopularEvent($eventName);
        $players = self::seedPopularPlayers(10 + $count);
        $puzzles = [];

        for ($i = 1; $i <= $count; $i++) {
            $puzzleId = self::seedPopularPuzzle(sprintf('%s %02d', $namePrefix, $i), approvedAgo: '-3 days');
            self::seedPopularResults($puzzleId, array_slice($players, 0, 10 + $count - $i), competitionId: $eventId);
            $puzzles[] = $puzzleId;
        }

        return ['puzzles' => $puzzles, 'eventId' => $eventId, 'eventName' => $eventName];
    }
}
