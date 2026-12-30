<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\PlayerIdentification;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

readonly final class SearchPlayers
{
    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * Organiser and admin tooling passes includeHidden: blocking someone must not make them
     * unassignable at an event the blocker runs.
     *
     * @return list<PlayerIdentification>
     */
    public function fulltext(string $search, null|int $limit = null, bool $includeHidden = false): array
    {
        return array_map(self::identification(...), $this->rows($search, $limit, $includeHidden, withTotal: false));
    }

    /**
     * The site search's players (docs/features/site-search.md): fulltext()'s rows for a viewer (blocked players never,
     * private ones by the exact code only) and how many there are in all - a window count over the very same filtered
     * statement, so the number never holds a player the rows would not show
     *
     * @return array{list<PlayerIdentification>, int}
     */
    public function fulltextCounted(string $search, int $limit): array
    {
        $rows = $this->rows($search, $limit, includeHidden: false, withTotal: true);
        $total = (int) ($rows[0]['total_count'] ?? 0);

        return [array_map(self::identification(...), $rows), $total];
    }

    /**
     * Whom of these the viewer may name, by the words the search shows them with - for a choice that comes back from the page: a
     * private player is their code. Never across a block, whoever made it: the search still offers somebody who blocked the viewer,
     * as every page shows them, because leaving them out would tell. So does saying that they were left out here.
     *
     * @param list<string> $playerIds
     *
     * @return array<string, string> id => name
     */
    public function namesToPick(string $viewerId, array $playerIds): array
    {
        if ($playerIds === []) {
            return [];
        }

        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('player');
        /** @var list<array{id: string, name: null|string, code: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            "SELECT id, CASE WHEN {$isPrivate} THEN NULL ELSE name END AS name, code FROM player WHERE id IN (:playerIds) AND id <> :viewerId AND NOT EXISTS (SELECT 1 FROM user_block WHERE user_block.blocker_id = player.id AND user_block.blocked_id = :viewerId)" . $this->hiddenPlayers->sqlExclude('player.id'),
            ['playerIds' => $playerIds, 'viewerId' => $viewerId],
            ['playerIds' => ArrayParameterType::STRING],
        );

        return array_map(static fn (array $row): string => PlayerDisplayName::of($row['name'], $row['code']), array_column($rows, null, 'id'));
    }

    /**
     * @param array{player_id: string, player_name: null|string, player_country: null|string, player_code: string, player_avatar: null|string, is_private: bool, player_city: null|string, total_count?: int} $row
     */
    private static function identification(array $row): PlayerIdentification
    {
        unset($row['total_count']);

        return PlayerIdentification::fromDatabaseRow($row);
    }

    /**
     * @return list<array{player_id: string, player_name: null|string, player_country: null|string, player_code: string, player_avatar: null|string, is_private: bool, player_city: null|string, total_count?: int}>
     */
    private function rows(string $search, null|int $limit, bool $includeHidden, bool $withTotal): array
    {
        $notHidden = $includeHidden ? '' : $this->hiddenPlayers->sqlExclude('player.id');

        // A private player is found by their exact player code only - the handle they hand out
        // themselves, e.g. to be added to a pair/team time - and then without name, avatar,
        // country or town. Players on their allow list find them like anybody else.
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('player');

        // A search of 3+ characters is answered by the trigram index custom_player_search_trgm, which
        // holds the IMMUTABLE wrapper immutable_unaccent() - the WHERE has to use the same expressions
        // (docs/database-indexes.md). 1-2 characters give no trigram to look up: those scan the table,
        // where plain unaccent() is about twice as fast per row as the wrapper. Same rows either way.
        $unaccent = mb_strlen($search) >= 3 ? 'immutable_unaccent' : 'unaccent';

        // Counted before LIMIT, over the same WHERE
        $total = $withTotal ? ', COUNT(*) OVER () AS total_count' : '';

        $query = <<<SQL
SELECT
    id AS player_id,
    CASE WHEN {$isPrivate} THEN NULL ELSE name END AS player_name,
    CASE WHEN {$isPrivate} THEN NULL ELSE country END AS player_country,
    code AS player_code,
    CASE WHEN {$isPrivate} THEN NULL ELSE avatar END AS player_avatar,
    {$isPrivate} AS is_private,
    CASE WHEN {$isPrivate} THEN NULL ELSE city END AS player_city,
    (
      CASE
        WHEN LOWER(code) = LOWER(:searchQuery) THEN 6 -- Exact match on code with diacritics
        WHEN LOWER(unaccent(code)) = LOWER(unaccent(:searchQuery)) THEN 4 -- Exact match on code without diacritics
        WHEN LOWER(code) LIKE LOWER(:searchEndLikeQuery) OR LOWER(code) LIKE LOWER(:searchStartLikeQuery) THEN 4 -- Code starting/ending with search query (diacritics)
        WHEN LOWER(unaccent(code)) LIKE LOWER(unaccent(:searchEndLikeQuery)) OR LOWER(unaccent(code)) LIKE LOWER(unaccent(:searchStartLikeQuery)) THEN 3 -- Code starting/ending with search query without diacritics
        WHEN LOWER(code) LIKE LOWER(:searchFullLikeQuery) THEN 3 -- Partial match on code with search query (diacritics)
        WHEN LOWER(unaccent(code)) LIKE LOWER(unaccent(:searchFullLikeQuery)) THEN 2 -- Partial match on code with search query without diacritics
        ELSE 0
      END
      +
      CASE
        WHEN LOWER(name) = LOWER(:searchQuery) THEN 5 -- Exact match on name with diacritics
        WHEN LOWER(unaccent(name)) = LOWER(unaccent(:searchQuery)) THEN 3 -- Exact match on name without diacritics
        WHEN LOWER(name) LIKE LOWER(:searchEndLikeQuery) OR LOWER(name) LIKE LOWER(:searchStartLikeQuery) THEN 3 -- Name starting/ending with search query (diacritics)
        WHEN LOWER(unaccent(name)) LIKE LOWER(unaccent(:searchEndLikeQuery)) OR LOWER(unaccent(name)) LIKE LOWER(unaccent(:searchStartLikeQuery)) THEN 2 -- Name starting/ending with search query without diacritics
        WHEN LOWER(name) LIKE LOWER(:searchFullLikeQuery) THEN 2 -- Partial match on name with search query (diacritics)
        WHEN LOWER(unaccent(name)) LIKE LOWER(unaccent(:searchFullLikeQuery)) THEN 1 -- Partial match on name with search query without diacritics
        ELSE 0
      END
    ) AS match_score
    {$total}
FROM player
WHERE (
    LOWER(name) LIKE LOWER(:searchFullLikeQuery) OR LOWER(code) LIKE LOWER(:searchFullLikeQuery)
    OR LOWER({$unaccent}(name)) LIKE LOWER(unaccent(:searchFullLikeQuery)) OR LOWER({$unaccent}(code)) LIKE LOWER(unaccent(:searchFullLikeQuery))
)
    AND ({$isPrivate} = false OR LOWER(code) = LOWER(:searchQuery))
    {$notHidden}
ORDER BY match_score DESC, code
SQL;

        if ($limit !== null) {
            $query .= ' LIMIT ' . $limit;
        }

        /** @var list<array{player_id: string, player_name: null|string, player_country: null|string, player_code: string, player_avatar: null|string, is_private: bool, player_city: null|string, total_count?: int}> $rows */
        $rows = $this->database
            ->executeQuery($query, [
                'searchQuery' => $search,
                'searchStartLikeQuery' => "%$search",
                'searchEndLikeQuery' => "$search%",
                'searchFullLikeQuery' => "%$search%",
                'limit' => $limit,
            ])
            ->fetchAllAssociative();

        return $rows;
    }
}
