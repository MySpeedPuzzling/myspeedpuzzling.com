<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueLinkParticipant;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;

/**
 * The participants of a league's events the viewer may COMPETITION_EDIT (the caller passes only those events), for the
 * teams page: the name the organiser typed or imported, the event, the ticket key (trimmed + lower-cased external id -
 * the key LeagueIdentity matches a team's tickets on) and the entries the participant has in the league's rounds (with a result entered or not).
 * Organiser tooling - removed participants left out, no player profile read. One statement, none for no events.
 */
readonly final class GetLeagueLinkParticipants
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $competitionIds only events the viewer may COMPETITION_EDIT
     * @param list<string> $roundIds the league's rounds - the entries read
     *
     * @return array<string, LeagueLinkParticipant> by participant id (lower case), in name order
     */
    public function ofCompetitions(array $competitionIds, array $roundIds): array
    {
        $competitionIds = array_values(array_filter(array_map(strtolower(...), $competitionIds), Uuid::isValid(...)));
        $roundIds = array_values(array_filter(array_map(strtolower(...), $roundIds), Uuid::isValid(...)));

        if ($competitionIds === []) {
            return [];
        }

        /** @var list<array{id: string, name: string, competition_id: string, competition_name: string, ticket: null|string, player_id: null|string, connected_via: null|string, entries: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    cp.id::text AS id,
    cp.name,
    c.id::text AS competition_id,
    c.name AS competition_name,
    NULLIF(lower(trim(cp.external_id)), '') AS ticket,
    cp.player_id::text AS player_id,
    cp.connected_via,
    (
        SELECT json_agg(json_build_object(
            'round', cpr.round_id,
            'ref', CASE WHEN cpr.team_id IS NOT NULL THEN 'team:' || cpr.team_id::text ELSE 'participant_round:' || cpr.id::text END,
            'recorded', COALESCE(ct.result_entered_at, cpr.result_entered_at) IS NOT NULL
        ))::text
        FROM competition_participant_round cpr
        LEFT JOIN competition_team ct ON ct.id = cpr.team_id
        WHERE cpr.participant_id = cp.id
            AND cpr.round_id IN (:roundIds)
    ) AS entries
FROM competition_participant cp
INNER JOIN competition c ON c.id = cp.competition_id
WHERE cp.deleted_at IS NULL
    AND cp.competition_id IN (:competitionIds)
ORDER BY cp.name, cp.id
SQL, [
            'competitionIds' => $competitionIds,
            // No round yet: a nil id matches nothing
            'roundIds' => $roundIds !== [] ? $roundIds : [Uuid::NIL],
        ], [
            'competitionIds' => ArrayParameterType::STRING,
            'roundIds' => ArrayParameterType::STRING,
        ]);

        $participants = [];

        foreach ($rows as $row) {
            /** @var list<array{round: string, ref: string, recorded: bool}> $entries */
            $entries = $row['entries'] !== null ? json_decode($row['entries'], true, flags: JSON_THROW_ON_ERROR) : [];
            $refs = [];

            foreach ($entries as $entry) {
                $refs[strtolower($entry['ref'])] = ['roundId' => strtolower($entry['round']), 'recorded' => $entry['recorded']];
            }

            $id = strtolower($row['id']);
            $participants[$id] = new LeagueLinkParticipant(
                participantId: $id,
                name: $row['name'],
                competitionId: strtolower($row['competition_id']),
                competitionName: $row['competition_name'],
                ticket: $row['ticket'],
                entries: $refs,
                playerId: $row['player_id'] !== null ? strtolower($row['player_id']) : null,
                confirmed: ParticipantLinkMethod::tryFrom((string) $row['connected_via'])?->isConfirmed() === true,
            );
        }

        return $participants;
    }
}
