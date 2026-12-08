<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

/**
 * The puzzles of a league's nights (every round of its weeks, regular and make-up) - what SetLeagueDivisionPuzzles
 * accepts a choice for. Ids only, nothing shown.
 */
readonly final class GetLeagueNightPuzzleIds
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<string> lower case
     */
    public function ofLeague(string $leagueId): array
    {
        if (Uuid::isValid($leagueId) === false) {
            return [];
        }

        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(<<<SQL
SELECT DISTINCT crp.puzzle_id
FROM league_week_round lwr
INNER JOIN league_week w ON w.id = lwr.week_id
INNER JOIN competition_round_puzzle crp ON crp.round_id = lwr.round_id
WHERE w.league_id = :leagueId
SQL, [
            'leagueId' => $leagueId,
        ]);

        return array_map(strtolower(...), $ids);
    }
}
