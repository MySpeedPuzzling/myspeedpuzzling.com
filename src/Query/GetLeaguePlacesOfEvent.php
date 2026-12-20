<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;

/**
 * The leagues an event holds regular nights of, with every event and place of those leagues (organiser side only -
 * drafts and unpublished leagues included; the caller names only what the viewer may edit). One statement.
 */
readonly final class GetLeaguePlacesOfEvent
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<array{league_id: string, league_name: string, competition_id: string, competition_name: string, place: null|string}>
     *         a row per league, event and place of its regular nights (make-ups left out), by league, then first night
     */
    public function of(string $competitionId): array
    {
        /** @var list<array{league_id: string, league_name: string, competition_id: string, competition_name: string, place: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT l.id::text AS league_id, l.name AS league_name, c.id::text AS competition_id, c.name AS competition_name, lwr.place
FROM league_week_round lwr
INNER JOIN league_week lw ON lw.id = lwr.week_id
INNER JOIN league l ON l.id = lw.league_id
INNER JOIN competition_round cr ON cr.id = lwr.round_id
INNER JOIN competition c ON c.id = cr.competition_id
WHERE lwr.make_up = false
    AND lw.league_id IN (
        SELECT own_week.league_id
        FROM league_week_round own
        INNER JOIN league_week own_week ON own_week.id = own.week_id
        INNER JOIN competition_round own_round ON own_round.id = own.round_id
        WHERE own_round.competition_id = :competitionId AND own.make_up = false
    )
GROUP BY l.id, l.name, c.id, c.name, lwr.place
ORDER BY l.name, l.id, MIN(cr.starts_at), lwr.place
SQL,
            ['competitionId' => $competitionId],
        );

        return $rows;
    }
}
