<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\ResultSocial\ApplaudedBy;
use SpeedPuzzling\Web\Results\ResultSocial\ReactionCounts;
use SpeedPuzzling\Web\Results\ResultSocial\Reactor;
use SpeedPuzzling\Web\Results\ResultSocial\ReactorsPage;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

/**
 * Reactions on results (docs/features/home-feed/phase-3-reactions-share.md "Read model"). The counts are aggregates over
 * everybody - unfiltered, like every count on the site; "who applauded" keeps the viewer's blocks and private profiles.
 * Callers pass only ids the viewer may open (GetReactableResult).
 */
readonly final class GetResultReactions
{
    public const int PAGE = 50;

    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * One grouped statement: the applause count and whether the viewer applauded (applause rows only - the removed
     * "Want it" rows wait for the release-2 cleanup and are never counted). The count is an aggregate.
     *
     * `$withNames` (the result detail, the react answer and the counts refresh of a page showing the line) adds, in the
     * same statement, "Applauded by Anna, Petr and 3 others" (ApplaudedBy): the first nameable applauders other than the
     * viewer in the list's order and the list's counts - the fragments of applauders(), so the line never disagrees with
     * the list it opens. Off for every other caller: the feed and the lists pay nothing.
     *
     * @param list<string> $timeIds
     * @return array<string, ReactionCounts> keyed by the time id (lower case); every asked id that exists comes back
     */
    public function countsFor(array $timeIds, null|string $viewerId, bool $withNames = false): array
    {
        $ids = array_values(array_unique(array_map('strtolower', array_filter($timeIds, static fn (string $id): bool => Uuid::isValid($id)))));

        if ($ids === []) {
            return [];
        }

        $viewer = $viewerId !== null && Uuid::isValid($viewerId) ? strtolower($viewerId) : null;
        $secret = PuzzleSecrecy::sqlSecret('p');
        $reactable = GetReactableResult::sqlReactable('pst', 'p');

        $namesColumns = '';
        $namesJoins = '';

        if ($withNames) {
            // The list's fragments (applauders()), on their own aliases: the viewer left out here (they are "you", from
            // `applauded`), the viewer's own blocks, private players only counted, the people they follow first
            $notViewer = $viewer === null ? '' : " AND ar.player_id <> '{$viewer}'::uuid";
            $notHidden = $this->hiddenPlayers->sqlExclude('ar.player_id');
            $isPrivate = $this->privateProfileAccess->sqlIsPrivate('ap');
            $followed = $this->sqlFollowed($viewer, 'ar.player_id');
            $limit = ApplaudedBy::MAX_NAMED;
            $namesColumns = <<<SQL
,
    by_counts.nameable AS by_nameable,
    by_counts.masked AS by_masked,
    by_names.names AS by_names
SQL;
            $namesJoins = <<<SQL

    LEFT JOIN LATERAL (
        SELECT
            COUNT(*) FILTER (WHERE NOT ({$isPrivate})) AS nameable,
            COUNT(*) FILTER (WHERE {$isPrivate}) AS masked
        FROM result_reaction ar
            INNER JOIN player ap ON ap.id = ar.player_id
        WHERE ar.solving_time_id = pst.id
            AND ar.kind = 'applause'
            {$notViewer}
            {$notHidden}
    ) by_counts ON true
    LEFT JOIN LATERAL (
        SELECT json_agg(json_build_object('name', first_named.name, 'code', first_named.code) ORDER BY first_named.followed DESC, first_named.created_at DESC, first_named.id DESC) AS names
        FROM (
            SELECT ap.name, ap.code, ar.created_at, ar.id, {$followed} AS followed
            FROM result_reaction ar
                INNER JOIN player ap ON ap.id = ar.player_id
            WHERE ar.solving_time_id = pst.id
                AND ar.kind = 'applause'
                AND NOT ({$isPrivate})
                {$notViewer}
                {$notHidden}
            ORDER BY followed DESC, ar.created_at DESC, ar.id DESC
            LIMIT {$limit}
        ) first_named
    ) by_names ON true
SQL;
        }

        $sql = <<<SQL
SELECT
    pst.id AS time_id,
    (SELECT COUNT(*) FROM result_reaction r WHERE r.solving_time_id = pst.id AND r.kind = 'applause') AS applause,
    (CAST(:viewerId AS UUID) IS NOT NULL AND EXISTS (
        SELECT 1 FROM result_reaction r WHERE r.solving_time_id = pst.id AND r.kind = 'applause' AND r.player_id = CAST(:viewerId AS UUID)
    )) AS applauded,
    {$secret} AS secret,
    (p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp) AS image_held,
    {$reactable} AS reactable{$namesColumns}
FROM puzzle_solving_time pst
    INNER JOIN puzzle p ON p.id = pst.puzzle_id{$namesJoins}
WHERE pst.id IN (:ids)
SQL;

        /** @var list<array{time_id: string, applause: int, applauded: bool, secret: bool, image_held: bool, reactable: bool, by_nameable?: int, by_masked?: int, by_names?: null|string}> $rows */
        $rows = $this->database->executeQuery($sql, [
            'ids' => $ids,
            'viewerId' => $viewer,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ], [
            'ids' => ArrayParameterType::STRING,
        ])->fetchAllAssociative();

        $counts = [];

        foreach ($rows as $row) {
            $counts[strtolower($row['time_id'])] = new ReactionCounts(
                timeId: $row['time_id'],
                applause: (int) $row['applause'],
                applauded: $row['applauded'],
                secret: $row['secret'],
                imageHeld: $row['image_held'],
                reactable: $row['reactable'],
                applaudedBy: $withNames ? new ApplaudedBy(
                    viewerApplauded: $row['applauded'],
                    named: self::decodeNamed($row['by_names'] ?? null),
                    nameableOthers: (int) ($row['by_nameable'] ?? 0),
                    masked: (int) ($row['by_masked'] ?? 0),
                ) : null,
            );
        }

        return $counts;
    }

    /**
     * "Who applauded": the viewer first ("You"), then the people they follow (their favourites), then newest first.
     * Players the viewer blocks are left out (one way, the viewer's own blocks - the list never says how many); a player
     * private to the viewer is never a row - only counted for the closing line of the last page - except the viewer
     * themself, who always sees their own row. One statement. `$pageSize` is smaller for the desktop popover (8).
     */
    public function applauders(string $timeId, int $offset = 0, null|string $viewerId = null, int $pageSize = self::PAGE): ReactorsPage
    {
        if (Uuid::isValid($timeId) === false) {
            return new ReactorsPage([], false, 0, 0);
        }

        $offset = max(0, $offset);
        $pageSize = max(1, min(self::PAGE, $pageSize));
        $limit = $pageSize + 1;
        $notHidden = $this->hiddenPlayers->sqlExclude('r.player_id');
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('p');
        $viewerId = $viewerId !== null && Uuid::isValid($viewerId) ? strtolower($viewerId) : null;
        // A private viewer's own applause is theirs to see: never "1 private puzzler" for themself
        $notViewer = $viewerId === null ? '' : " AND r.player_id <> '{$viewerId}'::uuid";
        $isPrivate = "({$isPrivate}{$notViewer})";
        $isViewer = $viewerId === null ? 'false' : "(r.player_id = '{$viewerId}'::uuid)";
        $followed = $this->sqlFollowed($viewerId, 'r.player_id');

        $sql = <<<SQL
WITH visible AS MATERIALIZED (
    SELECT r.player_id, r.created_at, r.id, {$isPrivate} AS masked, {$isViewer} AS is_viewer, {$followed} AS followed
    FROM result_reaction r
        INNER JOIN player p ON p.id = r.player_id
    WHERE r.solving_time_id = :timeId
        AND r.kind = 'applause'
        {$notHidden}
)
SELECT
    p.id AS player_id,
    p.name AS player_name,
    p.code AS player_code,
    p.avatar AS player_avatar,
    p.country AS player_country,
    visible.is_viewer,
    visible.followed,
    (SELECT COUNT(*) FROM visible WHERE visible.masked) AS private_count,
    (SELECT COUNT(*) FROM result_reaction t WHERE t.solving_time_id = :timeId AND t.kind = 'applause') AS total
FROM visible
    INNER JOIN player p ON p.id = visible.player_id
WHERE visible.masked = false
ORDER BY visible.is_viewer DESC, visible.followed DESC, visible.created_at DESC, visible.id DESC
LIMIT :limit OFFSET :offset
SQL;

        /** @var list<array{player_id: string, player_name: null|string, player_code: string, player_avatar: null|string, player_country: null|string, is_viewer: bool, followed: bool, private_count: int, total: int}> $rows */
        $rows = $this->database->executeQuery($sql, [
            'timeId' => $timeId,
            'limit' => $limit,
            'offset' => $offset,
        ])->fetchAllAssociative();

        $hasMore = count($rows) > $pageSize;
        $rows = array_slice($rows, 0, $pageSize);
        $privateCount = 0;
        $total = $rows !== [] ? (int) $rows[0]['total'] : 0;

        if ($rows === [] && $offset === 0) {
            // Nobody nameable: the closing line still says how many private applauders there are
            /** @var array{private_count: int, total: int}|false $counts */
            $counts = $this->database->executeQuery(<<<SQL
SELECT
    COUNT(*) FILTER (WHERE {$isPrivate} {$notHidden}) AS private_count,
    COUNT(*) AS total
FROM result_reaction r
    INNER JOIN player p ON p.id = r.player_id
WHERE r.solving_time_id = :timeId
    AND r.kind = 'applause'
SQL, ['timeId' => $timeId])->fetchAssociative();
            $privateCount = $counts !== false ? (int) $counts['private_count'] : 0;
            $total = $counts !== false ? (int) $counts['total'] : 0;
        } elseif ($rows !== [] && $hasMore === false) {
            $privateCount = (int) $rows[0]['private_count'];
        }

        return new ReactorsPage(
            reactors: array_map(static fn (array $row): Reactor => new Reactor(
                playerId: $row['player_id'],
                playerName: $row['player_name'],
                playerCode: $row['player_code'],
                playerAvatar: $row['player_avatar'],
                playerCountry: $row['player_country'],
                isViewer: $row['is_viewer'],
                followed: $row['followed'],
            ), $rows),
            hasMore: $hasMore,
            privateCount: $privateCount,
            nextOffset: $offset + $pageSize,
            total: $total,
        );
    }

    /**
     * Is the applauder one of the viewer's favourites (player.favorite_players, a json list of player ids) - "who
     * applauded" and "Applauded by" put the people the viewer follows first. `$viewerId` is a validated lower-case uuid.
     */
    private function sqlFollowed(null|string $viewerId, string $playerColumn): string
    {
        if ($viewerId === null) {
            return 'false';
        }

        return <<<SQL
EXISTS (
            SELECT 1
            FROM player viewer
                CROSS JOIN LATERAL json_array_elements_text(viewer.favorite_players::json) AS favorite_id
            WHERE viewer.id = '{$viewerId}'::uuid AND favorite_id = {$playerColumn}::text
        )
SQL;
    }

    /**
     * @return list<array{name: null|string, code: string}>
     */
    private static function decodeNamed(null|string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        if (is_array($decoded) === false) {
            return [];
        }

        $named = [];

        foreach ($decoded as $person) {
            if (is_array($person) === false || is_string($person['code'] ?? null) === false) {
                continue;
            }

            $named[] = [
                'name' => is_string($person['name'] ?? null) ? $person['name'] : null,
                'code' => $person['code'],
            ];
        }

        return $named;
    }
}
