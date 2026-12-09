<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\SpotlightPeople;
use SpeedPuzzling\Web\Results\SpotlightPerson;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Value\CommunityScope;

/**
 * The Community page's People lists - Most followed, New faces - for the world or one country, in one statement over
 * the precomputed community_player_stats (docs/features/players-page/README.md; Most active is GetMostActivePeople).
 *
 * Public profiles only, for everybody: nobody is ranked differently for different viewers. Players the viewer hides
 * are filtered inside each ranked list, so the ranks close up (docs/features/player-blocklist.md).
 *
 * The page reads it through CommunityPeopleLists (a shared cache of rows(), refreshed with the community stats cron);
 * forScope() is the live statement it falls back to.
 *
 * @phpstan-type SpotlightRow array{
 *     list: string,
 *     list_rank: int|string,
 *     list_position: int|string,
 *     player_id: string,
 *     player_code: string,
 *     player_name: null|string,
 *     player_country: null|string,
 *     player_avatar: null|string,
 *     registered_at: string,
 *     solved_total: int|string,
 *     favorites_count: int|string,
 *     computed_at: null|string,
 * }
 */
readonly final class GetSpotlightPeople
{
    // Rows per list: five shown, five more behind "Show more"
    public const int LIMIT = 10;

    // New faces: registered within this many days, with at least one result
    public const int NEW_FACES_DAYS = 14;

    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private ClockInterface $clock,
    ) {
    }

    public function forScope(CommunityScope $scope): SpotlightPeople
    {
        return self::hydrate($this->rows($scope, self::LIMIT)['rows']);
    }

    /**
     * New faces start here: registered at or after it.
     */
    public function newFacesSince(): DateTimeImmutable
    {
        return $this->clock->now()->modify(sprintf('-%d days', self::NEW_FACES_DAYS));
    }

    /**
     * The statement: up to `$limit` rows per list, ordered by list and position, and the community stats run they were
     * counted in (`computed_at` of the world's All time facts row - every table of the run carries the same one; null
     * before the first run and when neither list has anybody).
     *
     * @return array{computedAt: null|string, rows: list<SpotlightRow>}
     */
    public function rows(CommunityScope $scope, int $limit): array
    {
        $parameters = [
            'newSince' => $this->newFacesSince()->format('Y-m-d H:i:s'),
        ];
        $inScope = '';

        if ($scope->country !== null) {
            $inScope = 'AND p.country = :country';
            $parameters['country'] = $scope->country->name;
        }

        $notHidden = $this->hiddenPlayers->sqlExclude('p.id');
        $mostFollowed = SpotlightPeople::MOST_FOLLOWED;
        $newFaces = SpotlightPeople::NEW_FACES;

        $columns = <<<SQL
    people.player_id,
    people.player_code,
    people.player_name,
    people.player_country,
    people.player_avatar,
    people.registered_at,
    people.solved_total,
    people.favorites_count,
    -- The run these numbers come from (CommunityPeopleLists keys its cache entries by it)
    (SELECT cps.computed_at FROM community_period_stats cps WHERE cps.scope = 'world' AND cps.period = 'all_time') AS computed_at
SQL;

        // Every list reads the same people once (one join of the stats with the players), keeps its first rows by a
        // top-N sort and ranks only those: a rank of a first row counts the rows above it, which are all among them.
        // Ranking every row before the cut sorted and windowed the whole list three times (production 2026-12-05,
        // world: 23-26 ms -> 12-14 ms, the same rows).
        $query = <<<SQL
WITH people AS MATERIALIZED (
    SELECT
        p.id AS player_id,
        p.code AS player_code,
        p.name AS player_name,
        p.country AS player_country,
        p.avatar AS player_avatar,
        p.registered_at,
        s.solved_total,
        s.favorites_count
    FROM community_player_stats s
    JOIN player p ON p.id = s.player_id
    WHERE p.is_private = false
        -- Only who can be on a list: a follower, or a new face
        AND (s.favorites_count > 0 OR (p.registered_at >= :newSince AND s.solved_total > 0))
        {$inScope}
        {$notHidden}
),
most_followed AS (
    SELECT people.*
    FROM people
    WHERE people.favorites_count > 0
    ORDER BY people.favorites_count DESC, people.solved_total DESC, people.player_id
    LIMIT {$limit}
),
new_faces AS (
    SELECT people.*
    FROM people
    WHERE people.registered_at >= :newSince
        AND people.solved_total > 0
    ORDER BY people.registered_at DESC, people.player_id
    LIMIT {$limit}
)
SELECT
    '{$mostFollowed}' AS list,
    RANK() OVER (ORDER BY people.favorites_count DESC) AS list_rank,
    ROW_NUMBER() OVER (ORDER BY people.favorites_count DESC, people.solved_total DESC, people.player_id) AS list_position,
{$columns}
FROM most_followed people
UNION ALL
SELECT
    '{$newFaces}',
    ROW_NUMBER() OVER (ORDER BY people.registered_at DESC, people.player_id),
    ROW_NUMBER() OVER (ORDER BY people.registered_at DESC, people.player_id),
{$columns}
FROM new_faces people
ORDER BY list, list_position
SQL;

        /** @var list<SpotlightRow> $rows */
        $rows = $this->database->executeQuery($query, $parameters)->fetchAllAssociative();

        return [
            'computedAt' => $rows[0]['computed_at'] ?? null,
            'rows' => $rows,
        ];
    }

    /**
     * The lists from rows() as they are shown - their ranks and order already final.
     *
     * @param list<SpotlightRow> $rows
     */
    public static function hydrate(array $rows): SpotlightPeople
    {
        $mostFollowedPeople = [];
        $newFacesPeople = [];

        foreach ($rows as $row) {
            $person = SpotlightPerson::fromDatabaseRow([
                'player_id' => $row['player_id'],
                'player_code' => $row['player_code'],
                'player_name' => $row['player_name'],
                'player_country' => $row['player_country'],
                'player_avatar' => $row['player_avatar'],
                'list_rank' => $row['list_rank'],
                'registered_at' => $row['registered_at'],
                'solved_total' => $row['solved_total'],
                'favorites_count' => $row['favorites_count'],
            ]);

            if ($row['list'] === SpotlightPeople::MOST_FOLLOWED) {
                $mostFollowedPeople[] = $person;
            } else {
                $newFacesPeople[] = $person;
            }
        }

        return new SpotlightPeople(
            mostFollowed: $mostFollowedPeople,
            newFaces: $newFacesPeople,
        );
    }
}
