<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\ResultSocial\ReactableResult;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

/**
 * May the viewer open these results, may they react, may the tracker share them (docs/features/home-feed/
 * phase-3-reactions-share.md "Reactions: the rules"). Exactly the result detail's visibility (GetPuzzleResultDetail):
 * the viewer's own blocks only (HiddenPlayers, one way - a blocked player still sees the blocker's result), a private
 * tracker only through PrivateProfileAccess, a pair/team visible while any member is, never a relay leg. One statement
 * for every id; ids the viewer may not open are left out.
 */
readonly final class GetReactableResult
{
    public const int MAX_IDS = 60;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * "May be applauded" as a SQL condition, for a batch read that cannot ask forViewer() row by row (the profile's
     * lists - docs/features/home-feed/phase-3-reactions-share.md "On the profile"): a tracker, not needing verification,
     * finished, no relay leg, no secret puzzle, a puzzle with a brand - exactly what read() calls reactable among the
     * rows it returns (GetReactableResultAgreementTest). Who may open the result is the caller's page's rule. Uses the
     * `:now` parameter.
     */
    public static function sqlReactable(string $pstAlias, string $puzzleAlias): string
    {
        $notRelay = IsRelayResult::notRelay($pstAlias);
        $secret = PuzzleSecrecy::sqlSecret($puzzleAlias);

        return "({$pstAlias}.player_id IS NOT NULL AND {$pstAlias}.suspicious = false AND {$pstAlias}.pieces_placed IS NULL"
            . " AND {$notRelay} AND {$puzzleAlias}.manufacturer_id IS NOT NULL AND NOT {$secret})";
    }

    /**
     * @param list<string> $timeIds
     * @return array<string, ReactableResult> keyed by the time id (lower case)
     */
    public function forViewer(array $timeIds, null|string $viewerId): array
    {
        return $this->read($timeIds, $viewerId, true);
    }

    /**
     * One result as a guest sees it - the story card, asked without a session by the apps' share bridge: nobody is
     * revealed and nobody is hidden. Whether it may be shared is ReactableResult::$isPublic, by the tracker's own setting.
     */
    public function forCard(string $timeId): null|ReactableResult
    {
        return $this->read([$timeId], null, false)[strtolower($timeId)] ?? null;
    }

    /**
     * @param list<string> $timeIds
     * @return array<string, ReactableResult>
     */
    private function read(array $timeIds, null|string $viewerId, bool $asViewer): array
    {
        $ids = array_values(array_unique(array_map('strtolower', array_filter($timeIds, static fn (string $id): bool => Uuid::isValid($id)))));
        $ids = array_slice($ids, 0, self::MAX_IDS);

        if ($ids === []) {
            return [];
        }

        // Solo: hidden with its player. Group: by its members alone - the result detail's rule
        $notHidden = $asViewer
            ? $this->hiddenPlayers->sqlExclude('(CASE WHEN pst.team IS NULL THEN pst.player_id END)') . $this->hiddenPlayers->sqlExcludeTeam('pst.team')
            : '';
        $trackerPrivate = $asViewer ? $this->privateProfileAccess->sqlIsPrivate('tracker') : 'tracker.is_private';
        $memberPrivate = $asViewer ? $this->privateProfileAccess->sqlIsPrivate('mp') : 'mp.is_private';
        $secret = PuzzleSecrecy::sqlSecret('p');
        $notRelay = IsRelayResult::notRelay('pst');

        $sql = <<<SQL
SELECT
    pst.id AS time_id,
    pst.puzzle_id,
    pst.player_id AS tracker_id,
    pst.seconds_to_solve,
    pst.tracked_at,
    pst.suspicious,
    pst.pieces_placed,
    (pst.team IS NOT NULL) AS is_group,
    COALESCE((
        SELECT json_agg(member.player ->> 'player_id')
        FROM json_array_elements(pst.team -> 'puzzlers') AS member(player)
        WHERE member.player ->> 'player_id' IS NOT NULL
    ), '[]'::json) AS member_ids,
    -- The share card follows the tracker's OWN setting, never a viewer's allow list
    COALESCE(tracker.is_private, false) AS tracker_own_private,
    COALESCE({$trackerPrivate}, false) AS tracker_private_for_viewer,
    -- A pair/team is hidden only when every member is a registered player private to the viewer
    CASE WHEN pst.team IS NOT NULL THEN NOT EXISTS (
        SELECT 1
        FROM json_array_elements(pst.team -> 'puzzlers') AS member(player)
            LEFT JOIN player mp ON mp.id = (member.player ->> 'player_id')::UUID
        WHERE mp.id IS NULL OR {$memberPrivate} = false
    ) ELSE false END AS group_all_private,
    {$secret} AS is_secret,
    (p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp) AS image_held
FROM puzzle_solving_time pst
    INNER JOIN puzzle p ON p.id = pst.puzzle_id
    LEFT JOIN player tracker ON tracker.id = pst.player_id
WHERE pst.id IN (:ids)
    AND {$notRelay}
    -- The result detail finds no result of a puzzle without a brand (GetPuzzleResultDetail) - neither does the gate
    AND p.manufacturer_id IS NOT NULL
    {$notHidden}
SQL;

        /** @var list<array{time_id: string, puzzle_id: string, tracker_id: null|string, seconds_to_solve: null|int, tracked_at: string, suspicious: bool, pieces_placed: null|int, is_group: bool, member_ids: string, tracker_own_private: bool, tracker_private_for_viewer: bool, group_all_private: bool, is_secret: bool, image_held: bool}> $rows */
        $rows = $this->database->executeQuery($sql, [
            'ids' => $ids,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ], [
            'ids' => ArrayParameterType::STRING,
        ])->fetchAllAssociative();

        $utc = new DateTimeZone('UTC');
        $results = [];

        foreach ($rows as $row) {
            $memberIds = json_decode($row['member_ids'], true);
            $memberIds = is_array($memberIds) ? array_values(array_filter($memberIds, 'is_string')) : [];

            $result = new ReactableResult(
                timeId: $row['time_id'],
                puzzleId: $row['puzzle_id'],
                trackerId: $row['tracker_id'],
                memberIds: $memberIds,
                reactable: false,
                isPublic: false,
                seconds: $row['seconds_to_solve'],
                trackedAt: new DateTimeImmutable($row['tracked_at'], $utc),
            );

            $hiddenForViewer = $row['is_group'] ? $row['group_all_private'] : $row['tracker_private_for_viewer'];

            // The result detail 404s a private subject to everybody but its owners
            if ($hiddenForViewer && $result->isOwnedBy($viewerId) === false) {
                continue;
            }

            $reactable = $row['tracker_id'] !== null
                && $row['suspicious'] === false
                && $row['pieces_placed'] === null
                && $row['is_secret'] === false;

            $results[strtolower($row['time_id'])] = new ReactableResult(
                timeId: $result->timeId,
                puzzleId: $result->puzzleId,
                trackerId: $result->trackerId,
                memberIds: $result->memberIds,
                reactable: $reactable,
                isPublic: $reactable && $row['tracker_own_private'] === false && $row['image_held'] === false,
                seconds: $result->seconds,
                trackedAt: $result->trackedAt,
                commentable: $reactable,
                closedForVerification: $reactable === false
                    && $row['suspicious']
                    && $row['tracker_id'] !== null
                    && $row['pieces_placed'] === null
                    && $row['is_secret'] === false,
            );
        }

        return $results;
    }
}
