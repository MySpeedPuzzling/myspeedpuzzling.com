<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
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
     * One grouped statement: 👏 and ♡ counts (♡ = `want` rows on the result's CURRENT puzzle), and the viewer's own
     * flags - applauded, the puzzle on their wishlist, the puzzle in their collection.
     *
     * @param list<string> $timeIds
     * @return array<string, ReactionCounts> keyed by the time id (lower case); every asked id that exists comes back
     */
    public function countsFor(array $timeIds, null|string $viewerId): array
    {
        $ids = array_values(array_unique(array_map('strtolower', array_filter($timeIds, static fn (string $id): bool => Uuid::isValid($id)))));

        if ($ids === []) {
            return [];
        }

        $viewer = $viewerId !== null && Uuid::isValid($viewerId) ? strtolower($viewerId) : null;
        $secret = PuzzleSecrecy::sqlSecret('p');

        $sql = <<<SQL
SELECT
    pst.id AS time_id,
    (SELECT COUNT(*) FROM result_reaction r WHERE r.solving_time_id = pst.id AND r.kind = 'applause') AS applause,
    (SELECT COUNT(*) FROM result_reaction r WHERE r.solving_time_id = pst.id AND r.kind = 'want' AND r.puzzle_id = pst.puzzle_id) AS want,
    (CAST(:viewerId AS UUID) IS NOT NULL AND EXISTS (
        SELECT 1 FROM result_reaction r WHERE r.solving_time_id = pst.id AND r.kind = 'applause' AND r.player_id = CAST(:viewerId AS UUID)
    )) AS applauded,
    (SELECT w.remove_on_collection_add FROM wish_list_item w WHERE w.player_id = CAST(:viewerId AS UUID) AND w.puzzle_id = pst.puzzle_id LIMIT 1) AS wish_remove_on_collection_add,
    (CAST(:viewerId AS UUID) IS NOT NULL AND EXISTS (
        SELECT 1 FROM wish_list_item w WHERE w.player_id = CAST(:viewerId AS UUID) AND w.puzzle_id = pst.puzzle_id
    )) AS wished,
    (CAST(:viewerId AS UUID) IS NOT NULL AND EXISTS (
        SELECT 1 FROM result_reaction r WHERE r.solving_time_id = pst.id AND r.kind = 'want' AND r.player_id = CAST(:viewerId AS UUID)
    )) AS wanted_here,
    (CAST(:viewerId AS UUID) IS NOT NULL AND EXISTS (
        SELECT 1 FROM collection_item c WHERE c.player_id = CAST(:viewerId AS UUID) AND c.puzzle_id = pst.puzzle_id
    )) AS owned,
    {$secret} AS secret,
    (p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp) AS image_held
FROM puzzle_solving_time pst
    INNER JOIN puzzle p ON p.id = pst.puzzle_id
WHERE pst.id IN (:ids)
SQL;

        /** @var list<array{time_id: string, applause: int, want: int, applauded: bool, wish_remove_on_collection_add: null|bool, wished: bool, wanted_here: bool, owned: bool, secret: bool, image_held: bool}> $rows */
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
                want: (int) $row['want'],
                applauded: $row['applauded'],
                wished: $row['wished'],
                owned: $row['owned'],
                wishRemoveOnCollectionAdd: $row['wish_remove_on_collection_add'],
                wantedHere: $row['wanted_here'],
                secret: $row['secret'],
                imageHeld: $row['image_held'],
            );
        }

        return $counts;
    }

    /**
     * "Who applauded", newest first: players the viewer blocks are left out (one way, the viewer's own blocks - the
     * list never says how many); a player private to the viewer is never a row - only counted for the closing line of
     * the last page - except the viewer themself, who always sees their own row. One statement.
     */
    public function applauders(string $timeId, int $offset = 0, null|string $viewerId = null): ReactorsPage
    {
        if (Uuid::isValid($timeId) === false) {
            return new ReactorsPage([], false, 0, 0);
        }

        $offset = max(0, $offset);
        $limit = self::PAGE + 1;
        $notHidden = $this->hiddenPlayers->sqlExclude('r.player_id');
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('p');
        $viewerId = $viewerId !== null && Uuid::isValid($viewerId) ? strtolower($viewerId) : null;
        // A private viewer's own applause is theirs to see: never "1 private puzzler" for themself
        $notViewer = $viewerId === null ? '' : " AND r.player_id <> '{$viewerId}'::uuid";
        $isPrivate = "({$isPrivate}{$notViewer})";

        $sql = <<<SQL
WITH visible AS MATERIALIZED (
    SELECT r.player_id, r.created_at, r.id, {$isPrivate} AS masked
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
    (SELECT COUNT(*) FROM visible WHERE visible.masked) AS private_count
FROM visible
    INNER JOIN player p ON p.id = visible.player_id
WHERE visible.masked = false
ORDER BY visible.created_at DESC, visible.id DESC
LIMIT :limit OFFSET :offset
SQL;

        /** @var list<array{player_id: string, player_name: null|string, player_code: string, player_avatar: null|string, player_country: null|string, private_count: int}> $rows */
        $rows = $this->database->executeQuery($sql, [
            'timeId' => $timeId,
            'limit' => $limit,
            'offset' => $offset,
        ])->fetchAllAssociative();

        $hasMore = count($rows) > self::PAGE;
        $rows = array_slice($rows, 0, self::PAGE);
        $privateCount = 0;

        if ($rows === [] && $offset === 0) {
            // Nobody nameable: the closing line still says how many private applauders there are
            $count = $this->database->executeQuery(<<<SQL
SELECT COUNT(*)
FROM result_reaction r
    INNER JOIN player p ON p.id = r.player_id
WHERE r.solving_time_id = :timeId
    AND r.kind = 'applause'
    AND {$isPrivate}
    {$notHidden}
SQL, ['timeId' => $timeId])->fetchOne();
            $privateCount = is_numeric($count) ? (int) $count : 0;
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
            ), $rows),
            hasMore: $hasMore,
            privateCount: $privateCount,
            nextOffset: $offset + self::PAGE,
        );
    }
}
