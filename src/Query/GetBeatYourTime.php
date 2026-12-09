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
            : ' AND fe.id NOT IN (' . implode(', ', array_map(static fn (string $id): string => "'" . strtolower($id) . "'::uuid", $dismissed)) . ')';
        $muted = array_values(array_filter($hiddenPlayerIds, static fn (string $id): bool => Uuid::isValid($id)));
        $notMuted = $muted === []
            ? ''
            : ' AND pst.player_id NOT IN (' . implode(', ', array_map(static fn (string $id): string => "'" . strtolower($id) . "'::uuid", $muted)) . ')';

        $sql = <<<SQL
WITH my_puzzles AS MATERIALIZED (
    SELECT DISTINCT t.puzzle_id
    FROM puzzle_solving_time t
    WHERE t.player_id = :viewerId
        AND t.puzzling_type = 'solo'
        AND t.seconds_to_solve IS NOT NULL
        AND t.suspicious = false
        AND t.pieces_placed IS NULL
)
SELECT
    fe.id AS feed_event_id,
    fe.occurred_at,
    pst.id AS time_id,
    pst.seconds_to_solve,
    mine.best AS viewer_seconds,
    actor.id AS actor_id,
    actor.name AS actor_name,
    actor.code AS actor_code,
    actor.avatar AS actor_avatar,
    actor.country AS actor_country,
    p.id AS puzzle_id,
    p.name AS puzzle_name,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS puzzle_image
FROM feed_event fe
JOIN puzzle_solving_time pst ON pst.id = fe.solving_time_id
JOIN my_puzzles ON my_puzzles.puzzle_id = pst.puzzle_id
JOIN player actor ON actor.id = pst.player_id
JOIN puzzle p ON p.id = pst.puzzle_id
CROSS JOIN LATERAL (
    SELECT MIN(m.seconds_to_solve) AS best
    FROM puzzle_solving_time m
    WHERE m.player_id = :viewerId
        AND m.puzzle_id = pst.puzzle_id
        AND m.puzzling_type = 'solo'
        AND m.seconds_to_solve IS NOT NULL
        AND m.suspicious = false
        AND m.pieces_placed IS NULL
        AND m.tracked_at < fe.occurred_at
) mine
WHERE fe.kind = 'finish'
    AND fe.occurred_at >= :since
    AND fe.occurred_at <= :now
    AND pst.puzzling_type = 'solo'
    AND pst.seconds_to_solve IS NOT NULL
    AND pst.suspicious = false
    AND pst.pieces_placed IS NULL
    AND pst.relay_result_id IS NULL
    AND pst.player_id <> :viewerId
    AND actor.ranking_opted_out = false
    AND {$this->privateProfileAccess->sqlIsPublic('actor')}
    AND {$notSecret}
    AND mine.best IS NOT NULL
    AND pst.seconds_to_solve < mine.best
    AND (fe.facts ->> 'prev_best_seconds' IS NULL OR CAST(fe.facts ->> 'prev_best_seconds' AS INT) >= mine.best)
    {$this->hiddenPlayers->sqlExclude('pst.player_id')}{$notDismissed}{$notMuted}
ORDER BY fe.occurred_at DESC
LIMIT :limit
SQL;

        /** @var list<array{feed_event_id: string, occurred_at: string, time_id: string, seconds_to_solve: int|string, viewer_seconds: int|string, actor_id: string, actor_name: null|string, actor_code: string, actor_avatar: null|string, actor_country: null|string, puzzle_id: string, puzzle_name: string, puzzle_image: null|string}> $rows */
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
            seconds: (int) $row['seconds_to_solve'],
            viewerSeconds: (int) $row['viewer_seconds'],
            occurredAt: new DateTimeImmutable($row['occurred_at'], $utc),
        ), $rows);
    }
}
