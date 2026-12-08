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
 * Event photos for tests (docs/features/galleries.md E2, E3): an Official or a Community row written straight to the
 * table (with a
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

    /**
     * A Community upload written straight to the table (E3) - `$hidden` = hidden from the event by its team, `$held` =
     * uploaded while a round kept a picture back
     */
    public static function community(Connection $connection, string $competitionId, string $uploaderId, bool $held = false, bool $hidden = false, int $secondsAgo = 60): string
    {
        $id = Uuid::uuid7()->toString();
        $connection->executeStatement(
            'INSERT INTO event_photo (id, competition_id, kind, community_uploader_id, path, upload_metadata, sort, rights_confirmed_at, created_at, held_for_reveal, hidden_at)
             VALUES (:id, :competition, \'community\', :uploader, :path, NULL, NULL, ' . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . " - make_interval(secs => :ago), :held, " . ($hidden ? TestClock::SQL_NOW : 'NULL') . ')',
            [
                'id' => $id,
                'competition' => $competitionId,
                'uploader' => $uploaderId,
                'path' => EventPhotoLimits::pathForCommunity($competitionId),
                'ago' => $secondsAgo,
                'held' => $held ? 'true' : 'false',
            ],
        );

        return $id;
    }

    /**
     * `$blocker` blocks `$blocked` (their profile's "Block this player")
     */
    public static function block(Connection $connection, string $blocker, string $blocked): void
    {
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $blocker, 'blocked' => $blocked],
        );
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
     * A puzzle of the round whose picture is kept back - the event's hold is on. Answers the round puzzle's id. The kinds
     * of RoundPuzzleReveal::sqlImageHidden():
     * - `manual`: a secret until the organiser reveals it (a manual reveal not made yet - stopwatch is the same here);
     * - `scheduled`: a secret revealed at a moment an hour ahead;
     * - `unboxed`: not secret, but the round is unboxed and its results were never published (the picture waits for the
     *   first publish - publishResults()).
     *
     * @param 'manual'|'scheduled'|'unboxed' $kind
     */
    public static function keepAPictureBack(Connection $connection, string $roundId, string $puzzleId, string $kind = 'manual'): string
    {
        $id = Uuid::uuid7()->toString();

        if ($kind === 'unboxed') {
            $connection->executeStatement('UPDATE competition_round SET unboxed = true, results_first_published_at = NULL WHERE id = :round', ['round' => $roundId]);
        }

        $connection->executeStatement(
            'INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, unboxed, hide_until_round_starts, reveal_mode, reveal_at, hides_everywhere)
             VALUES (:id, :round, :puzzle, false, :secret, :mode, ' . ($kind === 'scheduled' ? TestClock::SQL_NOW . " + INTERVAL '1 hour'" : 'NULL') . ', false)',
            [
                'id' => $id,
                'round' => $roundId,
                'puzzle' => $puzzleId,
                'secret' => $kind === 'unboxed' ? 'false' : 'true',
                'mode' => $kind === 'scheduled' ? 'scheduled' : ($kind === 'unboxed' ? 'automatic' : 'manual'),
            ],
        );

        return $id;
    }

    /**
     * The round's results published for the first time - an unboxed round lets its pictures out
     */
    public static function publishResults(Connection $connection, string $roundId): void
    {
        $connection->executeStatement(
            'UPDATE competition_round SET results_first_published_at = ' . TestClock::SQL_NOW . " - INTERVAL '1 minute' WHERE id = :round",
            ['round' => $roundId],
        );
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
