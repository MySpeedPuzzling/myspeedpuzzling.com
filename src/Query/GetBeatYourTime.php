<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\HomeFeed\BeatYourTime;
use SpeedPuzzling\Web\Results\HomeFeed\FeedMember;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

/**
 * "Someone was faster than you" in the viewer's own feed (D2) - only overtakes: in the last 7 days somebody's solo timed
 * finish beat the viewer's solo timed best on that puzzle, the viewer's best was logged before that finish, and the
 * other player's previous best on it (the row's `prev_best_seconds` fact) was none or slower. Solo only on both sides;
 * relax solves, times needing verification, unfinished results and players opted out of rankings never count, on
 * either side. Private players (unless revealed), blocked players, players muted in the feed, secret puzzles and
 * dismissed cards are left out.
 * One statement.
 */
readonly final class GetBeatYourTime
{
    public const int DAYS = 7;
    public const int LIMIT = 20;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * Newest first
     *
     * @param list<string> $dismissedFeedEventIds
     * @param list<string> $hiddenPlayerIds the viewer's feed mutes ("Hide %name% from my feed")
     * @return list<BeatYourTime>
     */
    public function forViewer(string $viewerId, array $dismissedFeedEventIds, array $hiddenPlayerIds = []): array
    {
        if (Uuid::isValid($viewerId) === false) {
            return [];
        }

        $now = $this->clock->now();
        $notSecret = PuzzleSecrecy::sqlNotSecret('p');
        $dismissed = array_values(array_filter($dismissedFeedEventIds, static fn (string $id): bool => Uuid::isValid($id)));
        $notDismissed = $dismissed === []
            ? ''
            : ' AND r.id NOT IN (' . implode(', ', array_map(static fn (string $id): string => "'" . strtolower($id) . "'::uuid", $dismissed)) . ')';
        $muted = array_values(array_filter($hiddenPlayerIds, static fn (string $id): bool => Uuid::isValid($id)));
        $notMuted = $muted === []
            ? ''
            : ' AND r.player_id NOT IN (' . implode(', ', array_map(static fn (string $id): string => "'" . strtolower($id) . "'::uuid", $muted)) . ')';

        // Driven from the window, not from the viewer's puzzles: the results tracked in the last 7 days (the tracked_at
        // index, ~8k rows) on puzzles the viewer has a solo time on, each with its feed row - then the viewer's earlier
        // times on the same puzzles by a hash join. Joining every time ever logged on the viewer's puzzles first (the
        // statement before, 30-45 ms on production) read tens of thousands of old rows for nothing; this reads 4-12 ms.
        // GetBeatYourTimeTest pins it to the earlier statement's answers.
        $sql = <<<SQL
WITH mine AS MATERIALIZED (
    SELECT t.puzzle_id, t.seconds_to_solve, t.tracked_at
    FROM puzzle_solving_time t
    WHERE t.player_id = :viewerId
        AND t.puzzling_type = 'solo'
        AND t.seconds_to_solve IS NOT NULL
        AND t.suspicious = false
        AND t.pieces_placed IS NULL
),
recent AS MATERIALIZED (
    SELECT fe.id, fe.occurred_at, fe.facts, pst.id AS time_id, pst.puzzle_id, pst.player_id, pst.seconds_to_solve
    FROM puzzle_solving_time pst
    JOIN feed_event fe ON fe.solving_time_id = pst.id
    WHERE pst.tracked_at >= :since
        AND pst.tracked_at <= :now
        AND fe.kind = 'finish'
        AND fe.occurred_at >= :since
        AND fe.occurred_at <= :now
        AND pst.puzzling_type = 'solo'
        AND pst.seconds_to_solve IS NOT NULL
        AND pst.suspicious = false
        AND pst.pieces_placed IS NULL
        AND pst.relay_result_id IS NULL
        AND pst.player_id <> :viewerId
        AND pst.puzzle_id IN (SELECT puzzle_id FROM mine)
),
beaten AS (
    -- The viewer's best on the puzzle logged before that finish
    SELECT r.id, MIN(m.seconds_to_solve) AS best
    FROM recent r
    JOIN mine m ON m.puzzle_id = r.puzzle_id AND m.tracked_at < r.occurred_at
    GROUP BY r.id
)
SELECT
    r.id AS feed_event_id,
    r.occurred_at,
    r.time_id,
    r.seconds_to_solve,
    b.best AS viewer_seconds,
    actor.id AS actor_id,
    actor.name AS actor_name,
    actor.code AS actor_code,
    actor.avatar AS actor_avatar,
    actor.country AS actor_country,
    p.id AS puzzle_id,
    p.name AS puzzle_name,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS puzzle_image,
    p.pieces_count,
    brand.name AS brand_name
FROM beaten b
JOIN recent r ON r.id = b.id
JOIN player actor ON actor.id = r.player_id
JOIN puzzle p ON p.id = r.puzzle_id
LEFT JOIN manufacturer brand ON brand.id = p.manufacturer_id
WHERE actor.ranking_opted_out = false
    AND {$this->privateProfileAccess->sqlIsPublic('actor')}
    AND {$notSecret}
    AND r.seconds_to_solve < b.best
    AND (r.facts ->> 'prev_best_seconds' IS NULL OR CAST(r.facts ->> 'prev_best_seconds' AS INT) >= b.best)
    {$this->hiddenPlayers->sqlExclude('r.player_id')}{$notDismissed}{$notMuted}
ORDER BY r.occurred_at DESC, r.id DESC
LIMIT :limit
SQL;

        /** @var list<array{feed_event_id: string, occurred_at: string, time_id: string, seconds_to_solve: int|string, viewer_seconds: int|string, actor_id: string, actor_name: null|string, actor_code: string, actor_avatar: null|string, actor_country: null|string, puzzle_id: string, puzzle_name: string, puzzle_image: null|string, pieces_count: int|string, brand_name: null|string}> $rows */
        $rows = $this->database->executeQuery($sql, [
            'viewerId' => strtolower($viewerId),
            'now' => $now->format('Y-m-d H:i:s'),
            'since' => $now->modify('-' . self::DAYS . ' days')->format('Y-m-d H:i:s'),
            'limit' => self::LIMIT,
        ])->fetchAllAssociative();

        $utc = new DateTimeZone('UTC');

        return array_map(static fn (array $row): BeatYourTime => new BeatYourTime(
            feedEventId: $row['feed_event_id'],
            timeId: $row['time_id'],
            player: new FeedMember($row['actor_id'], $row['actor_name'], $row['actor_code'], $row['actor_avatar'], $row['actor_country'], false),
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            puzzleImage: $row['puzzle_image'],
            piecesCount: (int) $row['pieces_count'],
            brandName: $row['brand_name'],
            seconds: (int) $row['seconds_to_solve'],
            viewerSeconds: (int) $row['viewer_seconds'],
            occurredAt: new DateTimeImmutable($row['occurred_at'], $utc),
        ), $rows);
    }
}
