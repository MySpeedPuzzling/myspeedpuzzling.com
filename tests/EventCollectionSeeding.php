<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use PHPUnit\Framework\Assert;
use Ramsey\Uuid\Uuid;

/**
 * An event's collection for tests (docs/features/collections/event-collections.md), written straight to its tables, and
 * what its rules read: somebody going, a team member, a block, a puzzle kept secret.
 */
final class EventCollectionSeeding
{
    public static function ofEvent(Connection $connection, string $competitionId, string $whoCanAdd = 'attendees', string $whoCanSee = 'everybody', bool $enabled = true): string
    {
        return self::collection($connection, $competitionId, null, $whoCanAdd, $whoCanSee, $enabled);
    }

    public static function ofSeries(Connection $connection, string $seriesId, string $whoCanAdd = 'attendees', string $whoCanSee = 'everybody', bool $enabled = true): string
    {
        return self::collection($connection, null, $seriesId, $whoCanAdd, $whoCanSee, $enabled);
    }

    public static function entry(Connection $connection, string $collectionId, string $playerId, string $puzzleId, int $secondsAgo = 60): string
    {
        $id = Uuid::uuid7()->toString();
        $connection->executeStatement(
            'INSERT INTO event_collection_entry (id, collection_id, player_id, puzzle_id, added_at) VALUES (:id, :collection, :player, :puzzle, ' . TestClock::SQL_NOW . ' - make_interval(secs => :ago))',
            ['id' => $id, 'collection' => $collectionId, 'player' => $playerId, 'puzzle' => $puzzleId, 'ago' => $secondsAgo],
        );

        return $id;
    }

    public static function person(Connection $connection, string $collectionId, string $playerId): string
    {
        $id = Uuid::uuid7()->toString();
        $connection->executeStatement(
            'INSERT INTO event_collection_person (id, collection_id, player_id, added_at) VALUES (:id, :collection, :player, ' . TestClock::SQL_NOW . ')',
            ['id' => $id, 'collection' => $collectionId, 'player' => $playerId],
        );

        return $id;
    }

    /**
     * "I'm going" - `$left`: and then not any more
     */
    public static function going(Connection $connection, string $competitionId, string $playerId, bool $left = false): void
    {
        $connection->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, player_id, connected_at, source, deleted_at)
             VALUES (:id, 'Going Person', 'cz', :competition, :player, " . TestClock::SQL_NOW . ", 'self_joined', " . ($left ? TestClock::SQL_NOW : 'NULL') . ')',
            ['id' => Uuid::uuid7()->toString(), 'competition' => $competitionId, 'player' => $playerId],
        );
    }

    public static function team(Connection $connection, string $competitionId, string $playerId): void
    {
        $connection->executeStatement(
            'INSERT INTO competition_maintainer (competition_id, player_id) VALUES (:competition, :player)',
            ['competition' => $competitionId, 'player' => $playerId],
        );
    }

    /**
     * Not revealed yet
     */
    public static function keepSecret(Connection $connection, string $puzzleId): void
    {
        $connection->executeStatement(
            'UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '3 days' WHERE id = :id",
            ['id' => $puzzleId],
        );
    }

    public static function over(Connection $connection, string $competitionId): void
    {
        $connection->executeStatement(
            'UPDATE competition SET date_from = ' . TestClock::SQL_NOW . " - INTERVAL '3 days', date_to = " . TestClock::SQL_NOW . " - INTERVAL '2 days' WHERE id = :id",
            ['id' => $competitionId],
        );
    }

    /**
     * Every player with every puzzle, 40 more of these than the fixtures have
     *
     * @return int how many entries there are now
     */
    public static function everybodyBringsEverything(Connection $connection, string $collectionId): int
    {
        $connection->executeStatement(
            "INSERT INTO puzzle (id, name, pieces_count, approved, is_available, manufacturer_id)
             SELECT gen_uuid_v7(), 'Full table ' || n, 500, true, false, (SELECT manufacturer_id FROM puzzle WHERE id = :model) FROM generate_series(1, 40) n",
            ['model' => PuzzleFixture::PUZZLE_500_01],
        );
        $connection->executeStatement(
            'INSERT INTO event_collection_entry (id, collection_id, player_id, puzzle_id, added_at) SELECT gen_uuid_v7(), :collection, player.id, puzzle.id, ' . TestClock::SQL_NOW . ' FROM player CROSS JOIN puzzle ON CONFLICT DO NOTHING',
            ['collection' => $collectionId],
        );

        return self::entries($connection, $collectionId);
    }

    public static function entries(Connection $connection, string $collectionId): int
    {
        $count = $connection->fetchOne('SELECT COUNT(*) FROM event_collection_entry WHERE collection_id = :id', ['id' => $collectionId]);
        Assert::assertIsInt($count);

        return $count;
    }

    private static function collection(Connection $connection, null|string $competitionId, null|string $seriesId, string $whoCanAdd, string $whoCanSee, bool $enabled): string
    {
        $id = Uuid::uuid7()->toString();
        $connection->executeStatement(
            'INSERT INTO event_collection (id, competition_id, series_id, who_can_add, who_can_see, enabled, created_at, changed_at)
             VALUES (:id, :competition, :series, :add, :see, :enabled, ' . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            ['id' => $id, 'competition' => $competitionId, 'series' => $seriesId, 'add' => $whoCanAdd, 'see' => $whoCanSee, 'enabled' => $enabled ? 'true' : 'false'],
        );

        return $id;
    }
}
