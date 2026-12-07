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
 * last (clearPopularCache()), so no entry built from another test's rolled-back rows is ever read. quietFixtures() takes every fixture result and wish out of the windows, so only
 * what a test seeds is ranked.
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
     * Every fixture result suspicious (not counted) and every wish a year old - the windows hold only seeded rows
     */
    protected static function quietFixtures(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE puzzle_solving_time SET suspicious = true');
        $database->executeStatement(
            'UPDATE wish_list_item SET added_at = :old',
            ['old' => TestClock::now()->modify('-400 days')->format('Y-m-d H:i:s')],
        );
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
     * @param list<string> $playerIds
     */
    protected static function seedPopularWishes(string $puzzleId, array $playerIds, string $addedAgo = '-3 days'): void
    {
        $database = self::getContainer()->get(Connection::class);

        foreach ($playerIds as $playerId) {
            $database->executeStatement(
                'INSERT INTO wish_list_item (id, remove_on_collection_add, added_at, player_id, puzzle_id) VALUES (:id, false, :addedAt, :playerId, :puzzleId)',
                [
                    'id' => Uuid::uuid7()->toString(),
                    'addedAt' => TestClock::now()->modify($addedAgo)->format('Y-m-d H:i:s'),
                    'playerId' => $playerId,
                    'puzzleId' => $puzzleId,
                ],
            );
        }
    }

    /**
     * A public (approved, published) standalone event
     */
    protected static function seedPopularEvent(string $name, bool $draft = false): string
    {
        $id = Uuid::uuid7()->toString();

        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO competition (id, name, slug, approved_at, is_draft, date_from, date_to) VALUES (:id, :name, :slug, :approvedAt, :draft, :day, :day)',
            [
                'id' => $id,
                'name' => $name,
                'slug' => 'popular-' . substr(str_replace('-', '', $id), -12),
                'approvedAt' => TestClock::now()->modify('-60 days')->format('Y-m-d H:i:s'),
                'draft' => $draft,
                'day' => TestClock::now()->modify('-2 days')->format('Y-m-d'),
            ],
            ['draft' => ParameterType::BOOLEAN],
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
     * one Rising - 10 players and more, nobody before), the first 4 wished by 3 players. The strips repeat nothing the
     * page shows above them (the week's first 10 rows, then Rising, then New), so each strip also gets puzzles of its own:
     * Rising the week's rows after the 10th (the default 14 = 4 cards), New in the catalogue 4 puzzles approved 20 days
     * ago and solved 15 days ago by 3 players (the month only), Most wanted 4 old puzzles wished by 3 players.
     *
     * @return array{puzzles: list<string>, newInCatalogue: list<string>, mostWanted: list<string>, eventId: string, eventName: string}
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

            if ($i <= 4) {
                self::seedPopularWishes($puzzleId, array_slice($players, 0, 3));
            }

            $puzzles[] = $puzzleId;
        }

        $newInCatalogue = [];
        $mostWanted = [];

        for ($i = 1; $i <= 4; $i++) {
            $newInCatalogue[] = $puzzleId = self::seedPopularPuzzle(sprintf('%s New %02d', $namePrefix, $i), approvedAgo: '-20 days');
            self::seedPopularResults($puzzleId, array_slice($players, 0, 3), trackedAgo: '-15 days', finishedAgo: '-15 days');

            $mostWanted[] = $puzzleId = self::seedPopularPuzzle(sprintf('%s Wanted %02d', $namePrefix, $i), approvedAgo: '-400 days');
            self::seedPopularWishes($puzzleId, array_slice($players, 0, 3));
        }

        return ['puzzles' => $puzzles, 'newInCatalogue' => $newInCatalogue, 'mostWanted' => $mostWanted, 'eventId' => $eventId, 'eventName' => $eventName];
    }
}
