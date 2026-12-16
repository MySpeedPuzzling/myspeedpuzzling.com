<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\ResultSocial\ResultStoryFacts;
use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkUrl;
use SpeedPuzzling\Web\Value\EventResultsImport\UnclaimedSolo;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * What a result's story card draws (docs/features/home-feed/phase-3-reactions-share.md "The facts are the public
 * ones"): read with no viewer at all - the raw privacy setting, nobody hidden, nobody revealed - so the card is the
 * same bytes for whoever asks (the apps' share bridge comes without cookies). The caller has decided the result may be
 * shared (GetReactableResult::forCard()). Two statements: the result, and its place on the public solo leaderboard
 * when this attempt is the tracker's best.
 */
readonly final class GetResultStoryFacts
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function byTimeId(string $timeId): null|ResultStoryFacts
    {
        if (Uuid::isValid($timeId) === false) {
            return null;
        }

        /** @var false|array{time_id: string, puzzle_id: string, puzzle_name: string, brand_name: null|string, pieces_count: int, seconds: null|int, first_attempt: bool, unboxed: bool, puzzling_type: string, tracker_id: string, tracker_name: null|string, tracker_code: string, tracker_is_private: bool, tracker_avatar: null|string, finished_photo: null|string, puzzle_image: null|string, team_name: null|string, members: null|string, subject_best: null|int} $row */
        $row = $this->database->executeQuery(<<<SQL
SELECT
    pst.id AS time_id,
    pst.puzzle_id,
    p.name AS puzzle_name,
    m.name AS brand_name,
    p.pieces_count,
    pst.seconds_to_solve AS seconds,
    pst.first_attempt,
    pst.unboxed,
    pst.puzzling_type,
    tracker.id AS tracker_id,
    tracker.name AS tracker_name,
    tracker.code AS tracker_code,
    tracker.is_private AS tracker_is_private,
    tracker.avatar AS tracker_avatar,
    pst.finished_puzzle_photo AS finished_photo,
    p.image AS puzzle_image,
    (SELECT team.name FROM puzzling_team team WHERE team.id = pst.puzzling_team_id) AS team_name,
    -- The other members: a registered member only by their own public setting, never a private one
    CASE WHEN pst.team IS NOT NULL THEN (
        SELECT json_agg(COALESCE(NULLIF(BTRIM(mp.name), ''), '#' || UPPER(mp.code)) ORDER BY member.ordinality)
        FROM json_array_elements(pst.team -> 'puzzlers') WITH ORDINALITY AS member(player, ordinality)
            INNER JOIN player mp ON mp.id = (member.player ->> 'player_id')::UUID
        WHERE mp.id <> pst.player_id AND mp.is_private = false
    ) END AS members,
    CASE WHEN pst.seconds_to_solve IS NULL THEN NULL
        WHEN pst.team IS NULL THEN (
            SELECT MIN(best.seconds_to_solve) FROM puzzle_solving_time best
            WHERE best.player_id = pst.player_id AND best.puzzle_id = pst.puzzle_id AND best.puzzling_type = 'solo'
                AND best.team IS NULL AND best.seconds_to_solve IS NOT NULL AND best.suspicious = false
        )
        ELSE (
            SELECT MIN(best.seconds_to_solve) FROM puzzle_solving_time best
            WHERE best.puzzling_team_id = pst.puzzling_team_id AND best.puzzle_id = pst.puzzle_id AND best.puzzling_type = pst.puzzling_type
                AND best.seconds_to_solve IS NOT NULL AND best.suspicious = false
        )
    END AS subject_best
FROM puzzle_solving_time pst
    INNER JOIN puzzle p ON p.id = pst.puzzle_id
    INNER JOIN player tracker ON tracker.id = pst.player_id
    LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
WHERE pst.id = :timeId
SQL, ['timeId' => $timeId])->fetchAssociative();

        if ($row === false) {
            return null;
        }

        $personalBest = $row['seconds'] !== null && $row['subject_best'] !== null && $row['seconds'] <= $row['subject_best'];
        $rank = null;
        $total = null;

        if ($personalBest && $row['puzzling_type'] === 'solo' && $row['members'] === null) {
            [$rank, $total] = $this->publicSoloStanding($row['puzzle_id'], $row['tracker_id']);
        }

        $members = $row['members'] !== null ? json_decode($row['members'], true) : [];

        return new ResultStoryFacts(
            timeId: $row['time_id'],
            puzzleName: $row['puzzle_name'],
            brandName: $row['brand_name'] ?? '',
            piecesCount: $row['pieces_count'],
            seconds: $row['seconds'],
            firstTry: $row['first_attempt'],
            unboxed: $row['unboxed'],
            personalBest: $personalBest,
            rank: $rank,
            total: $total,
            playerName: PlayerDisplayName::of($row['tracker_name'], $row['tracker_code']),
            playerAvatar: $row['tracker_avatar'],
            withNames: is_array($members) ? array_values(array_filter($members, 'is_string')) : [],
            teamName: $row['team_name'],
            photoPath: $row['finished_photo'] ?? $row['puzzle_image'],
            isPhoto: $row['finished_photo'] !== null,
            address: $row['tracker_is_private'] ? null : ProfileLinkUrl::drawn($row['tracker_code']),
        );
    }

    /**
     * The public solo leaderboard as a guest sees it (GetPuzzleResultDetail::standing() without a viewer): best
     * timed, not needing verification, public players and unclaimed imported singles
     *
     * @return array{null|int, null|int}
     */
    private function publicSoloStanding(string $puzzleId, string $playerId): array
    {
        $row = $this->publicSoloCounts($puzzleId, $playerId);

        return $row === null || $row['total'] < 2 ? [null, null] : [1 + $row['faster'], $row['total']];
    }

    /**
     * Nobody else has a time on the puzzle that everybody sees - an imported event result counts too
     */
    public function isAloneOnTheBoard(string $puzzleId, string $playerId): bool
    {
        return ($this->publicSoloCounts($puzzleId, $playerId)['total'] ?? null) === 1;
    }

    /**
     * @return null|array{total: int, faster: int} null when the player has no time there
     */
    private function publicSoloCounts(string $puzzleId, string $playerId): null|array
    {
        $unclaimedSlot = UnclaimedSolo::sqlSlot('pst');

        /** @var false|array{subject_time: null|int, total: int, faster: int} $row */
        $row = $this->database->executeQuery(<<<SQL
WITH best AS (
    SELECT pst.player_id::text AS subject_id, MIN(pst.seconds_to_solve) AS best_time
    FROM puzzle_solving_time pst
        INNER JOIN player ON player.id = pst.player_id
    WHERE pst.puzzle_id = :puzzleId
        AND pst.puzzling_type = 'solo'
        AND pst.seconds_to_solve IS NOT NULL
        AND pst.suspicious = false
        AND (player.is_private = false OR player.id = :playerId)
    GROUP BY pst.player_id
    UNION ALL
    SELECT {$unclaimedSlot}, pst.seconds_to_solve
    FROM puzzle_solving_time pst
    WHERE pst.puzzle_id = :puzzleId
        AND pst.puzzling_type = 'solo'
        AND pst.player_id IS NULL
        AND pst.created_via = 'event_import'
        AND pst.seconds_to_solve IS NOT NULL
        AND pst.suspicious = false
)
SELECT
    (SELECT best_time FROM best WHERE subject_id = :playerId) AS subject_time,
    COUNT(*) AS total,
    COUNT(*) FILTER (WHERE best.best_time < (SELECT best_time FROM best WHERE subject_id = :playerId)) AS faster
FROM best
SQL, ['puzzleId' => $puzzleId, 'playerId' => $playerId])->fetchAssociative();

        if ($row === false || $row['subject_time'] === null) {
            return null;
        }

        return ['total' => (int) $row['total'], 'faster' => (int) $row['faster']];
    }
}
