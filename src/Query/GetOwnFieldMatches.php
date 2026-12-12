<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFilterField;
use SpeedPuzzling\Web\Services\OwnFieldFilter\OwnFieldFilterSql;

/**
 * The player's own results that their own fields' filter keeps, and the counts per value over a set of their results
 * (docs/features/own-field-filters.md) - for pages that filter in PHP (the profile's puzzle list, the statistics).
 * Own data only: the caller passes the signed-in player's id (OwnFieldMatches resolves it), and the join of the values
 * is OwnFieldFilterSql's - bound to that same player. Nothing of a value is selected: ids and counts.
 */
readonly final class GetOwnFieldMatches
{
    // The results the player tracked alone or is a registered member of - the rows of their profile and statistics
    private const string MINE = <<<SQL
mine AS (
    SELECT pst.id
    FROM puzzle_solving_time pst
    WHERE pst.player_id = :playerId
        AND pst.puzzling_team_id IS NULL
    UNION
    SELECT pst.id
    FROM puzzling_team_member member
    INNER JOIN puzzle_solving_time pst ON pst.puzzling_team_id = member.team_id
    WHERE member.player_id = :playerId
)
SQL;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array<string, true> result id => true, for a lookup per row
     */
    public function resultIds(string $playerId, OwnFieldFilterSql $ownFields): array
    {
        if (Uuid::isValid($playerId) === false || $ownFields->conditions === []) {
            return [];
        }

        $mine = self::MINE;
        $where = implode("\n    AND ", $ownFields->where());

        $query = <<<SQL
WITH {$mine}
SELECT pst.id
FROM mine
INNER JOIN puzzle_solving_time pst ON pst.id = mine.id
{$ownFields->join}
WHERE {$where}
SQL;

        $parameters = $ownFields->parameters;
        unset($parameters['ownfsort']);

        /** @var list<string> $ids */
        $ids = $this->database->executeQuery($query, [...$parameters, 'playerId' => $playerId], $ownFields->types)->fetchFirstColumn();

        return array_fill_keys($ids, true);
    }

    /**
     * The counts per value of the given fields over the given results of the player (facet counts, like My data's).
     *
     * @param list<OwnFilterField> $fields
     * @param list<string> $resultIds
     * @return array<string, array<string, int>> field id => raw value ('' = not filled) => results
     */
    public function counts(string $playerId, OwnFieldFilterSql $ownFields, array $fields, array $resultIds): array
    {
        $resultIds = array_values(array_filter($resultIds, Uuid::isValid(...)));

        if (Uuid::isValid($playerId) === false || $fields === [] || $resultIds === []) {
            return [];
        }

        $mine = self::MINE;
        $counts = $ownFields->countsOver($mine, <<<SQL
FROM mine
    INNER JOIN puzzle_solving_time pst ON pst.id = mine.id
    {$ownFields->join}
    WHERE pst.id = ANY(CAST(:ownfResultIds AS uuid[]))
SQL, $fields);

        $rows = $this->database->executeQuery(
            $counts['sql'],
            [...$counts['parameters'], 'playerId' => $playerId, 'ownfResultIds' => '{' . implode(',', $resultIds) . '}'],
            $counts['types'],
        )->fetchAllAssociative();

        return OwnFieldFilterSql::countsOf($rows);
    }
}
