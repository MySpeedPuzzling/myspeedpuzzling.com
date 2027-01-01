<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetOwnPaidRegistration;
use SpeedPuzzling\Web\Query\GetRefusedParticipantLinks;
use SpeedPuzzling\Web\Query\GetTimeProposals;
use SpeedPuzzling\Web\Query\RoundDivisionsJson;
use SpeedPuzzling\Web\Results\RoundDivision;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\OfficialResultsGuard;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\SiteSnapshot;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\PlayerReference;
use SpeedPuzzling\Web\Value\ParticipantImportRound;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * The event as it is - participants, round entries, pairs/teams, rounds and who holds results there - read once with
 * DBAL (no entity is touched), for both planners that change it: the participant import (ParticipantImportPlanner)
 * and the participants sheet (SheetChangesPlanner). One reader, so a file and a sheet always see the same event and
 * apply the same results guard (D11, official-results.md "Guards"). A constant number of statements for any event size.
 */
readonly final class SiteSnapshotReader
{
    public function __construct(
        private Connection $database,
        private OfficialResultsGuard $officialResultsGuard,
        private PrivateProfileAccess $privateProfileAccess,
        private HiddenPlayers $hiddenPlayers,
    ) {
    }

    /**
     * @return list<ParticipantImportRound> ordered by start, name, id
     */
    public function rounds(string $competitionId): array
    {
        return $this->roundsAndDivisions($competitionId)[0];
    }

    /**
     * The rounds (each with the divisions it uses) and the event's division list (shared-puzzles-and-divisions.md §3) -
     * one statement: the list rides on every round row (RoundDivisionsJson for the round's own), so an event without
     * divisions reads what it did. An event without rounds has no division anybody could be given.
     *
     * @return array{list<ParticipantImportRound>, list<RoundDivision>} rounds ordered by start, name, id; the event's
     *         divisions in its order (position, name)
     */
    public function roundsAndDivisions(string $competitionId): array
    {
        $roundDivisions = RoundDivisionsJson::sql('cr.id');
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT cr.id, cr.name, cr.category, cr.team_size,
    {$roundDivisions} AS divisions,
    (
        SELECT json_agg(json_build_object('id', d.id, 'name', d.name, 'shortName', d.short_name) ORDER BY d.position, d.name, d.id)
        FROM competition_division d
        WHERE d.competition_id = cr.competition_id
    ) AS event_divisions
FROM competition_round cr
WHERE cr.competition_id = :competitionId
ORDER BY cr.starts_at, cr.name, cr.id
SQL,
            ['competitionId' => $competitionId],
        );

        $rounds = [];
        $eventDivisions = [];
        foreach ($rows as $row) {
            /** @var array{id: string, name: string, category: string, team_size: null|int, divisions: null|string, event_divisions: null|string} $row */
            $rounds[] = new ParticipantImportRound(
                $row['id'],
                $row['name'],
                RoundCategory::from($row['category']),
                $row['team_size'] !== null ? (int) $row['team_size'] : null,
                RoundDivision::listFromJson($row['divisions']),
            );
            $eventDivisions = RoundDivision::listFromJson($row['event_divisions']);
        }

        return [$rounds, $eventDivisions];
    }

    /**
     * @param list<string> $playerReferences players the caller asks about - a sheet's player ids, a file's player cells
     *                                       (id, #code or profile link, PlayerReference). The players they name end up in
     *                                       SiteSnapshot::$existingPlayers / $players, what each one resolved to in
     *                                       SiteSnapshot::$references
     * @param string $stateVersion read by the caller BEFORE calling this: a change committed between the reads then makes
     *                             the plan stale, instead of a plan nobody saw carrying the newer version
     */
    public function read(string $competitionId, array $playerReferences, string $stateVersion): SiteSnapshot
    {
        $parameters = ['competitionId' => $competitionId];

        $participants = [];
        $refusing = GetRefusedParticipantLinks::sqlRefusingActions();
        $holdsPaid = GetOwnPaidRegistration::sql('cp', 'c');
        $participantRows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT cp.id, cp.name, cp.country, cp.external_id, cp.player_id, cp.deleted_at, cp.source, cp.organizer_note, cp.email, cp.phone, cp.name_hidden_at IS NOT NULL AS name_hidden, cp.name_deleted_at IS NOT NULL AS name_deleted, cp.deleted_name_key, cp.registration_status,
    cp.connected_via, p.name AS player_name, p.code AS player_code, {$this->privateProfileAccess->sqlIsPrivate('p')} AS player_is_private,
    -- Refused pairs (participant-linking.md D11): the players the log says no to for this row - an import never links them
    (
        SELECT string_agg(DISTINCT refusal.player_id::text, ',')
        FROM participant_link_log refusal
        WHERE refusal.competition_id = cp.competition_id AND refusal.participant_id = cp.id AND refusal.action IN ({$refusing})
    ) AS refused_player_ids,
    {$holdsPaid} AS holds_own_paid_registration
FROM competition_participant cp
INNER JOIN competition c ON c.id = cp.competition_id
LEFT JOIN player p ON p.id = cp.player_id
WHERE cp.competition_id = :competitionId
-- Active rows first, so a player's live row wins over a soft-deleted one with the same match
ORDER BY cp.deleted_at IS NOT NULL, cp.id
SQL,
            $parameters,
        );
        foreach ($participantRows as $row) {
            /** @var array{id: string, name: string, country: null|string, external_id: null|string, player_id: null|string, deleted_at: null|string, source: string, organizer_note: null|string, email: null|string, phone: null|string, name_hidden: bool, name_deleted: bool, deleted_name_key: null|string, registration_status: null|string, connected_via: null|string, player_name: null|string, player_code: null|string, player_is_private: null|bool, refused_player_ids: null|string, holds_own_paid_registration: bool} $row */
            $participants[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'country' => $row['country'],
                'externalId' => $row['external_id'],
                'playerId' => $row['player_id'],
                'playerName' => $row['player_name'],
                'deletedAt' => $row['deleted_at'] !== null ? new DateTimeImmutable($row['deleted_at']) : null,
                'selfJoined' => $row['source'] === 'self_joined',
                'organizerNote' => $row['organizer_note'],
                'email' => $row['email'],
                'phone' => $row['phone'],
                'nameHidden' => $row['name_hidden'],
                'nameDeleted' => $row['name_deleted'],
                'deletedNameKey' => $row['deleted_name_key'],
                'registrationStatus' => $row['registration_status'],
                'holdsOwnPaidRegistration' => $row['holds_own_paid_registration'],
                'connectedVia' => $row['player_id'] !== null ? $row['connected_via'] : null,
                'playerCode' => $row['player_code'],
                'playerMasked' => $row['player_id'] !== null && $this->masked($row['player_id'], $row['player_is_private'] === true),
                'refusedPlayerIds' => $row['refused_player_ids'] !== null ? explode(',', strtolower($row['refused_player_ids'])) : [],
            ];
        }

        $entries = [];
        $timeWaits = GetTimeProposals::sqlWaitsForEntry('cpr');
        $entryRows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT cpr.id, cpr.participant_id, cpr.round_id, cpr.team_id, cpr.division_id,
    (cpr.result_seconds IS NOT NULL OR cpr.result_pieces_placed IS NOT NULL OR cpr.result_did_not_start OR cpr.qualified_at IS NOT NULL OR cpr.result_puzzles IS NOT NULL) AS own_official_data,
    {$timeWaits} AS time_waits
FROM competition_participant_round cpr
INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
WHERE cp.competition_id = :competitionId
ORDER BY cpr.id
SQL,
            $parameters,
        );
        foreach ($entryRows as $row) {
            /** @var array{id: string, participant_id: string, round_id: string, team_id: null|string, division_id: null|string, own_official_data: bool, time_waits: bool} $row */
            $entries[] = [
                'id' => $row['id'],
                'participantId' => $row['participant_id'],
                'roundId' => $row['round_id'],
                'teamId' => $row['team_id'],
                'ownOfficialData' => $row['own_official_data'] === true,
                'timeWaits' => $row['time_waits'],
                'divisionId' => $row['division_id'] !== null ? strtolower($row['division_id']) : null,
            ];
        }

        $teams = [];
        $teamRows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT ct.id, ct.round_id, ct.name, ct.division_id, ct.table_number
FROM competition_team ct
INNER JOIN competition_round cr ON cr.id = ct.round_id
WHERE cr.competition_id = :competitionId
ORDER BY ct.id
SQL,
            $parameters,
        );
        foreach ($teamRows as $row) {
            /** @var array{id: string, round_id: string, name: null|string, division_id: null|string, table_number: null|int} $row */
            $teams[$row['id']] = ['id' => $row['id'], 'roundId' => $row['round_id'], 'name' => $row['name'], 'divisionId' => $row['division_id'] !== null ? strtolower($row['division_id']) : null, 'hasTable' => $row['table_number'] !== null];
        }

        // A result in a round of this event - the player's own, or as a member of a pair/team (D11)
        $results = [];
        $resultRows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT pst.player_id, pst.competition_round_id AS round_id
FROM puzzle_solving_time pst
INNER JOIN competition_round cr ON cr.id = pst.competition_round_id
WHERE cr.competition_id = :competitionId
    -- Not an imported event result nobody has claimed yet (docs/features/event-results-import/README.md)
    AND pst.player_id IS NOT NULL
UNION
SELECT ptm.player_id, pst.competition_round_id AS round_id
FROM puzzle_solving_time pst
INNER JOIN competition_round cr ON cr.id = pst.competition_round_id
INNER JOIN puzzling_team_member ptm ON ptm.team_id = pst.puzzling_team_id
WHERE cr.competition_id = :competitionId
    AND ptm.player_id IS NOT NULL
SQL,
            $parameters,
        );
        foreach ($resultRows as $row) {
            /** @var array{player_id: string, round_id: string} $row */
            $results[$row['player_id']][$row['round_id']] = true;
        }

        [$players, $references] = $this->resolvePlayers($playerReferences);
        [$rounds, $divisions] = $this->roundsAndDivisions($competitionId);

        return new SiteSnapshot(
            competitionId: $competitionId,
            rounds: $rounds,
            participants: $participants,
            entries: $entries,
            teams: $teams,
            results: $results,
            existingPlayers: array_fill_keys(array_keys($players), true),
            stateVersion: $stateVersion,
            officialResults: $this->officialResultsGuard->officialDataByParticipant($competitionId),
            officialTeams: $this->officialResultsGuard->teamsWithOfficialData($competitionId),
            players: $players,
            references: $references,
            divisions: $divisions,
        );
    }

    /**
     * Ids and codes in one statement (participant-linking.md §7.3). A code is the player's who holds it, or held it
     * before (`player_code_change`) - as long as only ONE player ever had it: a code that changed owner is never
     * guessed (R5, `code_changed_owner`), the organiser may have collected it from the earlier holder. A player's own
     * former code (changed since, nobody else took it) is theirs.
     *
     * @param list<string> $playerReferences
     * @return array{array<string, array{code: string, name: null|string, masked: bool}>, array<string, array{status: string, playerId: null|string}>}
     */
    private function resolvePlayers(array $playerReferences): array
    {
        $ids = [];
        $codes = [];
        foreach ($playerReferences as $cell) {
            $reference = PlayerReference::parse($cell);

            if ($reference?->playerId !== null) {
                $ids[$reference->playerId] = true;
            } elseif ($reference?->code !== null) {
                $codes[$reference->code] = true;
            }
        }

        if ($ids === [] && $codes === []) {
            return [[], []];
        }

        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('p');
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT p.id, p.code, p.name, {$isPrivate} AS is_private, NULL AS former_code
FROM player p
WHERE p.id IN (:ids) OR LOWER(p.code) IN (:codes)
UNION ALL
SELECT p.id, p.code, p.name, {$isPrivate} AS is_private, LOWER(pcc.previous_code) AS former_code
FROM player_code_change pcc
INNER JOIN player p ON p.id = pcc.player_id
WHERE LOWER(pcc.previous_code) IN (:codes)
SQL,
            ['ids' => array_keys($ids), 'codes' => array_map('strval', array_keys($codes))],
            ['ids' => ArrayParameterType::STRING, 'codes' => ArrayParameterType::STRING],
        );

        $players = [];
        /** @var array<string, array<string, true>> $holders code => player ids who hold or held it */
        $holders = [];
        foreach ($rows as $row) {
            /** @var array{id: string, code: string, name: null|string, is_private: bool, former_code: null|string} $row */
            $id = strtolower($row['id']);
            $players[$id] = ['code' => $row['code'], 'name' => $row['name'], 'masked' => $this->masked($id, $row['is_private'])];
            $holders[$row['former_code'] ?? strtolower($row['code'])][$id] = true;
        }

        $references = [];
        foreach (array_keys($ids) as $id) {
            $id = (string) $id;
            $references['id:' . $id] = isset($players[$id])
                ? ['status' => SiteSnapshot::REFERENCE_FOUND, 'playerId' => $id]
                : ['status' => SiteSnapshot::REFERENCE_UNKNOWN, 'playerId' => null];
        }
        foreach (array_keys($codes) as $code) {
            $code = (string) $code;
            $codeHolders = array_keys($holders[$code] ?? []);
            $references['code:' . $code] = match (count($codeHolders)) {
                0 => ['status' => SiteSnapshot::REFERENCE_UNKNOWN, 'playerId' => null],
                1 => ['status' => SiteSnapshot::REFERENCE_FOUND, 'playerId' => (string) $codeHolders[0]],
                default => ['status' => SiteSnapshot::REFERENCE_CODE_CHANGED_OWNER, 'playerId' => null],
            };
        }
        ksort($references);

        // Only the players a reference resolved to - a former holder of a code that changed owner is nobody's business
        $resolved = [];
        foreach ($references as $resolution) {
            if ($resolution['playerId'] !== null) {
                $resolved[$resolution['playerId']] = $players[$resolution['playerId']];
            }
        }
        ksort($resolved);

        return [$resolved, $references];
    }

    /**
     * The organiser's view of a profile, like the participants sheet's (O9): private to them (PrivateProfileAccess, in
     * the SQL) or blocked by them (HiddenPlayers) - shown as "the profile from your file", never named.
     */
    private function masked(string $playerId, bool $privateToViewer): bool
    {
        return $privateToViewer || $this->hiddenPlayers->isHidden($playerId);
    }
}
