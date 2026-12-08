<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Value\EventPhotoLimits;

/**
 * Event photos for tests (docs/features/galleries.md E2): an Official row written straight to the table (with a
 * production-shaped path), a background upload waiting in the player's stash (what the browser does before the attach),
 * and a round of the event that keeps a puzzle's picture back (EventPhotosHold).
 */
final class EventPhotoSeeding
{
    public static function official(Connection $connection, string $competitionId, string $uploaderId, int $sort, bool $held = false): string
    {
        $id = Uuid::uuid7()->toString();
        $connection->executeStatement(
            'INSERT INTO event_photo (id, competition_id, kind, official_uploader_id, path, upload_metadata, sort, rights_confirmed_at, created_at, held_for_reveal)
             VALUES (:id, :competition, \'official\', :uploader, :path, NULL, :sort, ' . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . " + make_interval(secs => :sort), :held)",
            [
                'id' => $id,
                'competition' => $competitionId,
                'uploader' => $uploaderId,
                'path' => EventPhotoLimits::pathForOfficial($competitionId),
                'sort' => $sort,
                'held' => $held ? 'true' : 'false',
            ],
        );

        return $id;
    }

    public static function pathOf(Connection $connection, string $photoId): string
    {
        $path = $connection->fetchOne('SELECT path FROM event_photo WHERE id = :id', ['id' => $photoId]);
        Assert::assertIsString($path);

        return $path;
    }

    /**
     * What the browser does: start a background upload, then PUT the photo where the presigned URL points
     */
    public static function stashed(ContainerInterface $container, string $playerId, string $bytes, string $name = 'photo.jpg', string $mime = 'image/jpeg'): string
    {
        $stash = $container->get(PhotoStash::class);
        $token = $stash->reserve($playerId, $name, $mime, strlen($bytes), null);
        Assert::assertIsString($token);
        $container->get(Filesystem::class)->write($stash->objectKey($playerId, $token), $bytes);

        return $token;
    }

    /**
     * A puzzle of the round kept secret until the organiser reveals it (a manual reveal not made yet) - the event's hold
     * is on. Answers the round puzzle's id.
     */
    public static function keepAPictureBack(Connection $connection, string $roundId, string $puzzleId): string
    {
        $id = Uuid::uuid7()->toString();
        $connection->executeStatement(
            "INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, unboxed, hide_until_round_starts, reveal_mode, hides_everywhere) VALUES (:id, :round, :puzzle, false, true, 'manual', false)",
            ['id' => $id, 'round' => $roundId, 'puzzle' => $puzzleId],
        );

        return $id;
    }

    /**
     * "Reveal now": a scheduled reveal a minute ago
     */
    public static function reveal(Connection $connection, string $roundPuzzleId): void
    {
        $connection->executeStatement(
            "UPDATE competition_round_puzzle SET reveal_mode = 'scheduled', reveal_at = " . TestClock::SQL_NOW . " - INTERVAL '1 minute' WHERE id = :id",
            ['id' => $roundPuzzleId],
        );
    }
}
