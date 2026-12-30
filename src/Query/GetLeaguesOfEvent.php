<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueOfEvent;
use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;

/**
 * The leagues that hold a round of an event, make-up nights included, by name (one statement). Organiser side only:
 * drafts and unpublished leagues are among them, so the caller names only those the viewer may open (LEAGUE_MANAGE).
 */
readonly final class GetLeaguesOfEvent
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<LeagueOfEvent>
     */
    public function of(string $competitionId): array
    {
        /** @var list<array{id: string, name: string, season_word: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT l.id::text AS id, l.name, l.rules->>'seasonWord' AS season_word
FROM league l
WHERE l.id IN (
    SELECT lw.league_id
    FROM competition_round cr
    INNER JOIN league_week_round lwr ON lwr.round_id = cr.id
    INNER JOIN league_week lw ON lw.id = lwr.week_id
    WHERE cr.competition_id = :competitionId
)
ORDER BY l.name, l.id
SQL,
            ['competitionId' => $competitionId],
        );

        return array_map(static fn (array $row): LeagueOfEvent => new LeagueOfEvent(
            id: $row['id'],
            name: $row['name'],
            seasonWord: LeagueSeasonWord::tryFrom($row['season_word'] ?? '') ?? LeagueSeasonWord::Week,
        ), $rows);
    }
}
