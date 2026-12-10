<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\ResultSocial\OvertakenPlayer;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

/**
 * Who a finish overtook - the receivers of "Someone was faster than you" (docs/features/home-feed/
 * phase-3-reactions-share.md "FasterThanYou"). phase 2's overtake rule (D2, GetBeatYourTime) seen from the finish: a
 * solo timed finish (not relax, not unfinished, not needing verification, not a relay leg, puzzle not secret) by a
 * PUBLIC player not opted out of rankings, faster than the receiver's solo timed best on the puzzle among the times
 * logged before the finish, where the finisher's previous best (`prev_best_seconds`) was none or not faster than that
 * best. GetOvertakenPlayersParityTest pins it against GetBeatYourTime. One statement.
 */
readonly final class GetOvertakenPlayers
{
    // Per receiver: at most one per puzzle and at most this many in 24 hours (D-q5)
    public const int PER_DAY = 3;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Every receiver by the rule alone - no settings, blocks or caps (the parity test's side)
     *
     * @return list<OvertakenPlayer>
     */
    public function receiversOf(string $timeId): array
    {
        return $this->read($timeId, null, false);
    }

    /**
     * The receivers to notify now, at most $limit: followers of the finisher first, then the nearest best. Leaves out
     * a receiver with a block either way, one who muted the finisher in the feed, one whose beat switch is off (stored,
     * else off while opted out of rankings - FeedCardKind::BeatYourTime), one the flag is off for (not an admin while
     * $reactionsOn is false), and the caps: one per puzzle per 24 h, PER_DAY in 24 h.
     *
     * @return list<OvertakenPlayer>
     */
    public function byFinish(string $timeId, int $limit, bool $reactionsOn): array
    {
        return $this->read($timeId, $limit, $reactionsOn);
    }

    /**
     * @return list<OvertakenPlayer>
     */
    private function read(string $timeId, null|int $limit, bool $reactionsOn): array
    {
        if (Uuid::isValid($timeId) === false) {
            return [];
        }

        $notSecret = PuzzleSecrecy::sqlNotSecret('p');
        $perDay = self::PER_DAY;
        $receiverRules = $limit === null ? '' : <<<SQL
    AND NOT EXISTS (
        SELECT 1 FROM user_block ub
        WHERE (ub.blocker_id = receiver.id AND ub.blocked_id = finish.player_id)
            OR (ub.blocker_id = finish.player_id AND ub.blocked_id = receiver.id)
    )
    AND (CAST(:reactionsOn AS BOOLEAN) OR receiver.is_admin)
    -- Only from players the receiver follows (2026-12-10, Jan: "do as you recommend" after the 7-day measure on
    -- production: every overtaken player = ~18,100 bell rows a week to 3,500 people, p90 16 each; followed only =
    -- ~2,100 to 676, p90 7). Strangers who pass you stay on Home's "Beat your time" card
    AND EXISTS (
        SELECT 1 FROM json_array_elements_text(receiver.favorite_players::json) AS followed(id)
        WHERE LOWER(followed.id) = LOWER(finish.player_id::text)
    )
    -- The beat switch: stored, else on unless opted out of rankings (one switch for the feed card and this)
    AND COALESCE((fs.kinds ->> 'beat_your_time')::BOOLEAN, receiver.ranking_opted_out = false)
    -- Muted in the receiver's feed
    AND NOT COALESCE(fs.hidden_player_ids::jsonb @> to_jsonb(ARRAY[LOWER(finish.player_id::text)]), false)
    -- One per puzzle per 24 hours, at most {$perDay} a day
    AND NOT EXISTS (
        SELECT 1 FROM notification n
            INNER JOIN puzzle_solving_time nt ON nt.id = n.target_solving_time_id
        WHERE n.player_id = receiver.id
            AND n.type = 'FasterThanYou'
            AND n.notified_at > :dayAgo
            AND nt.puzzle_id = finish.puzzle_id
    )
    AND (
        SELECT COUNT(*) FROM notification n
        WHERE n.player_id = receiver.id
            AND n.type = 'FasterThanYou'
            AND n.notified_at > :dayAgo
    ) < {$perDay}
SQL;
        $limitSql = $limit === null ? '' : 'LIMIT ' . max(0, $limit);

        $sql = <<<SQL
WITH finish AS MATERIALIZED (
    SELECT f.id, f.puzzle_id, f.player_id, f.seconds_to_solve, fe.occurred_at, fe.facts ->> 'prev_best_seconds' AS prev_best
    FROM puzzle_solving_time f
        INNER JOIN feed_event fe ON fe.solving_time_id = f.id AND fe.kind = 'finish'
        INNER JOIN player actor ON actor.id = f.player_id
        INNER JOIN puzzle p ON p.id = f.puzzle_id
    WHERE f.id = :timeId
        AND f.puzzling_type = 'solo'
        AND f.seconds_to_solve IS NOT NULL
        AND f.suspicious = false
        AND f.pieces_placed IS NULL
        AND f.relay_result_id IS NULL
        AND actor.ranking_opted_out = false
        -- A push names the finisher: never a private one, whoever they reveal themself to
        AND actor.is_private = false
        AND {$notSecret}
),
bests AS (
    SELECT m.player_id, MIN(m.seconds_to_solve) AS best
    FROM finish
        INNER JOIN puzzle_solving_time m ON m.puzzle_id = finish.puzzle_id
    WHERE m.puzzling_type = 'solo'
        AND m.player_id IS NOT NULL
        AND m.player_id <> finish.player_id
        AND m.seconds_to_solve IS NOT NULL
        AND m.suspicious = false
        AND m.pieces_placed IS NULL
        AND m.tracked_at < finish.occurred_at
    GROUP BY m.player_id
)
SELECT
    receiver.id AS player_id,
    bests.best,
    EXISTS (
        SELECT 1 FROM json_array_elements_text(receiver.favorite_players::json) AS favorite(id)
        WHERE LOWER(favorite.id) = LOWER(finish.player_id::text)
    ) AS follows
FROM bests
    CROSS JOIN finish
    INNER JOIN player receiver ON receiver.id = bests.player_id
    LEFT JOIN feed_settings fs ON fs.player_id = receiver.id
WHERE finish.seconds_to_solve < bests.best
    AND (finish.prev_best IS NULL OR CAST(finish.prev_best AS INT) >= bests.best)
{$receiverRules}
ORDER BY follows DESC, bests.best ASC, receiver.id
{$limitSql}
SQL;

        $parameters = [
            'timeId' => $timeId,
            // PuzzleSecrecy::sqlNotSecret() compares hide_until with :now
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ];

        if ($limit !== null) {
            $parameters['reactionsOn'] = $reactionsOn ? 'true' : 'false';
            $parameters['dayAgo'] = $this->clock->now()->modify('-24 hours')->format('Y-m-d H:i:s');
        }

        /** @var list<array{player_id: string, best: int|string, follows: bool}> $rows */
        $rows = $this->database->executeQuery($sql, $parameters)->fetchAllAssociative();

        return array_map(static fn (array $row): OvertakenPlayer => new OvertakenPlayer(
            playerId: $row['player_id'],
            bestSeconds: (int) $row['best'],
            followsFinisher: $row['follows'],
        ), $rows);
    }
}
