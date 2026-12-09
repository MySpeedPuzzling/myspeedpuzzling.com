<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Value\CommunityScope;

/**
 * The read-time guard of the Community page's cached person lists (CommunityPeopleLists): which of the cached people
 * may still be listed - a public profile, in the scope's country, not hidden from the viewer - with their name, code,
 * country and avatar as they are now, and the community stats run the database holds now. One statement, by primary
 * key; whatever changed since the cache entry was built (a profile made private, a new name or country) shows on the
 * next render.
 *
 * Public profiles only, for everybody, like the lists themselves (GetMostActivePeople, GetSpotlightPeople).
 */
readonly final class GetCommunityListedPlayers
{
    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
    ) {
    }

    /**
     * @param list<string> $playerIds
     * @return array{
     *     computedAt: null|string,
     *     players: array<string, array{player_code: string, player_name: null|string, player_country: null|string, player_avatar: null|string}>,
     * }
     */
    public function stillListed(CommunityScope $scope, array $playerIds): array
    {
        $ids = array_values(array_filter($playerIds, static fn (string $id): bool => Uuid::isValid($id)));
        $parameters = ['ids' => '{' . implode(',', $ids) . '}'];
        $inScope = '';

        if ($scope->country !== null) {
            $inScope = 'AND p.country = :country';
            $parameters['country'] = $scope->country->name;
        }

        $notHidden = $this->hiddenPlayers->sqlExclude('p.id');

        // One row for the run even when no listed player is left (LEFT JOIN from it)
        $query = <<<SQL
SELECT
    run.computed_at,
    p.id AS player_id,
    p.code AS player_code,
    p.name AS player_name,
    p.country AS player_country,
    p.avatar AS player_avatar
FROM (
    SELECT (SELECT cps.computed_at FROM community_period_stats cps WHERE cps.scope = 'world' AND cps.period = 'all_time') AS computed_at
) run
LEFT JOIN player p
    ON p.id = ANY(CAST(:ids AS uuid[]))
    AND p.is_private = false
    {$inScope}
    {$notHidden}
SQL;

        $computedAt = null;
        $players = [];

        foreach ($this->database->executeQuery($query, $parameters)->fetchAllAssociative() as $row) {
            /**
             * @var array{
             *     computed_at: null|string,
             *     player_id: null|string,
             *     player_code: null|string,
             *     player_name: null|string,
             *     player_country: null|string,
             *     player_avatar: null|string,
             * } $row
             */
            $computedAt = $row['computed_at'];

            if ($row['player_id'] === null || $row['player_code'] === null) {
                continue;
            }

            $players[$row['player_id']] = [
                'player_code' => $row['player_code'],
                'player_name' => $row['player_name'],
                'player_country' => $row['player_country'],
                'player_avatar' => $row['player_avatar'],
            ];
        }

        return [
            'computedAt' => $computedAt,
            'players' => $players,
        ];
    }
}
