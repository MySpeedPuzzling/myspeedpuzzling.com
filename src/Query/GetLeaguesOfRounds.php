<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The leagues rounds count for, with the league divisions each round is mapped to - organiser side only (drafts and
 * unpublished leagues included).
 */
readonly final class GetLeaguesOfRounds
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $roundIds
     * @return array<string, array{name: string, rounds: array<string, list<null|string>>}> league id => its name and, per
     *         round id, the division ids (null = a league without divisions)
     */
    public function ofRounds(array $roundIds): array
    {
        if ($roundIds === []) {
            return [];
        }

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT l.id AS league_id, l.name, lwr.round_id, lwr.league_division_id
FROM league_week_round lwr
INNER JOIN league_week lw ON lw.id = lwr.week_id
INNER JOIN league l ON l.id = lw.league_id
WHERE lwr.round_id IN (:roundIds)
ORDER BY l.name, l.id, lwr.id
SQL,
            ['roundIds' => $roundIds],
            ['roundIds' => ArrayParameterType::STRING],
        );

        $leagues = [];
        foreach ($rows as $row) {
            /** @var array{league_id: string, name: string, round_id: string, league_division_id: null|string} $row */
            $leagues[$row['league_id']] ??= ['name' => $row['name'], 'rounds' => []];
            $leagues[$row['league_id']]['rounds'][$row['round_id']][] = $row['league_division_id'];
        }

        return $leagues;
    }

    /**
     * The leagues one round is a night of, with their stored rules (the results desk's "counts as … in the league") -
     * organiser side only, like ofRounds()
     *
     * @return list<array{name: string, rules: array<mixed>}> by name
     */
    public function rulesOfRound(string $roundId): array
    {
        /** @var list<array{name: string, rules: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT l.name, l.rules
FROM league l
WHERE EXISTS (
    SELECT 1
    FROM league_week_round lwr
    INNER JOIN league_week lw ON lw.id = lwr.week_id
    WHERE lw.league_id = l.id AND lwr.round_id = :roundId
)
ORDER BY l.name, l.id
SQL,
            ['roundId' => $roundId],
        );

        $leagues = [];
        foreach ($rows as $row) {
            $rules = json_decode($row['rules'], true);
            $leagues[] = ['name' => $row['name'], 'rules' => is_array($rules) ? $rules : []];
        }

        return $leagues;
    }
}
