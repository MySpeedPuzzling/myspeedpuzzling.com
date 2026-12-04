<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\League\LeagueIdentity;

/**
 * Everything "who is which team" needs (plan §3.3), in one statement: the teams (removed ones marked - the plan's
 * GetLeagueEntrants folded in, one statement less), their tickets,
 * the participants of every event holding a round of the league (only `deleted_at IS NULL` - #24) with their MSP player
 * and ticket key, the links and the entry overrides. Built into a LeagueIdentity.
 *
 * Reads ids and team names only - people and results come from the round reads (OfficialEntrantsView /
 * GetRoundResultEntries), which apply the blocklist and private profiles.
 */
readonly final class GetLeagueParticipantEntrants
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array{identity: LeagueIdentity, teams: array<string, array{name: string, divisionId: null|string, groupId: null|string, removed: bool}>, tickets: array<string, list<string>>}
     *     teams in name order; tickets = team id => its ticket keys
     */
    public function read(string $leagueId): array
    {
        if (Uuid::isValid($leagueId) === false) {
            return ['identity' => new LeagueIdentity([], [], [], [], []), 'teams' => [], 'tickets' => []];
        }

        /** @var list<array{kind: string, a: null|string, b: null|string, c: null|string, d: null|string, e: null|bool, f: null|bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT 'team' AS kind, le.id::text AS a, le.division_id::text AS b, le.name AS c, le.group_id::text AS d, le.removed_at IS NOT NULL AS e, NULL::boolean AS f
FROM league_entrant le
WHERE le.league_id = :leagueId
UNION ALL
SELECT 'ticket', t.entrant_id::text, lower(trim(t.external_id)), NULL, NULL, NULL, NULL
FROM league_entrant_ticket t
WHERE t.league_id = :leagueId
UNION ALL
SELECT 'participant', cp.id::text, cp.player_id::text, NULLIF(lower(trim(cp.external_id)), ''), NULL, NULL, NULL
FROM competition_participant cp
WHERE cp.deleted_at IS NULL
    AND cp.competition_id IN (
        SELECT r.competition_id
        FROM league_week_round lwr
        INNER JOIN league_week w ON w.id = lwr.week_id
        INNER JOIN competition_round r ON r.id = lwr.round_id
        WHERE w.league_id = :leagueId
    )
UNION ALL
SELECT 'link', l.participant_id::text, l.entrant_id::text, l.kind, NULL, l.substitute, NULL
FROM league_entrant_link l
WHERE l.league_id = :leagueId
UNION ALL
SELECT 'entry', COALESCE('participant_round:' || el.participant_round_id::text, 'team:' || el.team_id::text), el.entrant_id::text, el.week_id::text, NULL, el.substitute, NULL
FROM league_entry_link el
WHERE el.league_id = :leagueId
SQL, [
            'leagueId' => $leagueId,
        ]);

        $teams = [];
        $teamsShown = [];
        $tickets = [];
        $ticketsOf = [];
        $participants = [];
        $links = [];
        $entryLinks = [];

        foreach ($rows as $row) {
            $a = strtolower((string) $row['a']);

            match ($row['kind']) {
                'team' => $teamsShown[$a] = ['name' => (string) $row['c'], 'divisionId' => $row['b'] !== null ? strtolower($row['b']) : null, 'groupId' => $row['d'] !== null ? strtolower($row['d']) : null, 'removed' => $row['e'] === true],
                'ticket' => $ticketsOf[$a][] = (string) $row['b'],
                'participant' => $participants[$a] = ['playerId' => $row['b'] !== null ? strtolower($row['b']) : null, 'ticket' => $row['c']],
                'link' => $links[] = ['participantId' => $a, 'entrantId' => strtolower((string) $row['b']), 'linked' => $row['c'] === 'linked', 'substitute' => $row['e'] === true],
                'entry' => $entryLinks[$a] = ['entrantId' => $row['b'] !== null ? strtolower($row['b']) : null, 'substitute' => $row['e'] === true, 'weekId' => $row['c'] !== null ? strtolower($row['c']) : null],
                default => null,
            };
        }

        // Deterministic whatever order the statement returns: teams by name then id, links by participant then team
        uksort($teamsShown, static fn (int|string $one, int|string $other): int => [mb_strtolower($teamsShown[$one]['name']), $teamsShown[$one]['name'], (string) $one] <=> [mb_strtolower($teamsShown[$other]['name']), $teamsShown[$other]['name'], (string) $other]);
        usort($links, static fn (array $one, array $other): int => [$one['participantId'], $one['entrantId']] <=> [$other['participantId'], $other['entrantId']]);

        foreach ($teamsShown as $id => $team) {
            $teams[$id] = ['divisionId' => $team['divisionId'], 'removed' => $team['removed']];
        }

        foreach ($ticketsOf as $entrantId => $keys) {
            sort($keys);
            $ticketsOf[$entrantId] = $keys;

            foreach ($keys as $key) {
                $tickets[$key] = (string) $entrantId;
            }
        }

        return [
            'identity' => new LeagueIdentity($participants, $links, $tickets, $entryLinks, $teams),
            'teams' => $teamsShown,
            'tickets' => $ticketsOf,
        ];
    }
}
