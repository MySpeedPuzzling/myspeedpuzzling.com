<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\League\Ranking\RankingToDo;

/**
 * Counts only - the organiser's pages of a ranking over time show them on every tab (1 statement).
 */
readonly final class GetRankingToDo
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function of(string $leagueId): RankingToDo
    {
        /** @var array{people: int, lines: int, rounds: int, imported: int, waiting: int, to_review: int} $row */
        $row = $this->database->fetchAssociative(<<<SQL
SELECT COUNT(DISTINCT pt.person_id) AS people, COUNT(*) AS lines, COUNT(DISTINCT pt.round_id) AS rounds,
    COUNT(pt.import_id) AS imported,
    COUNT(*) FILTER (WHERE pt.person_id IS NULL) AS waiting,
    COUNT(DISTINCT pt.person_id) FILTER (WHERE pt.matched_by = 'name' AND sn.id IS NOT NULL) AS to_review
FROM league_ranking_point pt
LEFT JOIN league_ranking_shared_name sn ON sn.league_id = pt.league_id AND sn.name_key = pt.name_key
WHERE pt.league_id = :leagueId
SQL, ['leagueId' => $leagueId]);

        return new RankingToDo($row['people'], $row['lines'], $row['rounds'], $row['imported'], $row['waiting'], $row['to_review']);
    }
}
