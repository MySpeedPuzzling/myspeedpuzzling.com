<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueEntryOverride;

/**
 * The entries a league's organiser set by hand (league_entry_link) for the teams page's "Set by hand" list: the entry,
 * its round, the team it counts for (null = not in this league), substitute and the week a make-up counts for. Ids
 * only - the names come from the participants of the events the viewer manages. One statement.
 */
readonly final class GetLeagueEntryOverrides
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<LeagueEntryOverride> oldest first
     */
    public function ofLeague(string $leagueId): array
    {
        if (Uuid::isValid($leagueId) === false) {
            return [];
        }

        /** @var list<array{ref: string, round_id: null|string, entrant_id: null|string, substitute: bool, week_id: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    COALESCE('participant_round:' || el.participant_round_id::text, 'team:' || el.team_id::text) AS ref,
    COALESCE(cpr.round_id, ct.round_id)::text AS round_id,
    el.entrant_id::text AS entrant_id,
    el.substitute,
    el.week_id::text AS week_id
FROM league_entry_link el
LEFT JOIN competition_participant_round cpr ON cpr.id = el.participant_round_id
LEFT JOIN competition_team ct ON ct.id = el.team_id
WHERE el.league_id = :leagueId
ORDER BY el.created_at, el.id
SQL, ['leagueId' => $leagueId]);

        return array_map(static fn (array $row): LeagueEntryOverride => new LeagueEntryOverride(
            entryRef: strtolower($row['ref']),
            roundId: $row['round_id'] !== null ? strtolower($row['round_id']) : null,
            entrantId: $row['entrant_id'] !== null ? strtolower($row['entrant_id']) : null,
            substitute: $row['substitute'],
            weekId: $row['week_id'] !== null ? strtolower($row['week_id']) : null,
        ), $rows);
    }
}
