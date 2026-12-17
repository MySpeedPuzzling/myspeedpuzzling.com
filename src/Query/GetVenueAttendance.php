<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\VenueAttendanceRow;
use SpeedPuzzling\Web\Results\VenueCandidateFacts;
use SpeedPuzzling\Web\Results\VenueNameCandidate;
use SpeedPuzzling\Web\Results\VenueWaitingCheckIn;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueNameMatcher;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;

/**
 * The hosts' attendance view of an event at the online venue (docs/features/online-competitions/venue.md §3) - organiser
 * tooling behind ONLINE_ROUNDS_MANAGE: the check-ins waiting for an answer (each with the participants its name may be,
 * VenueNameMatcher), and every person going with their arrival (`checkedInAt`). Organiser names only, a linked account is
 * a mark - no profile's identity, so nothing to withhold. Two statements, two more while
 * somebody waits.
 */
readonly final class GetVenueAttendance
{
    public function __construct(
        private Connection $database,
        private GetVenueNameCandidates $getVenueNameCandidates,
    ) {
    }

    /**
     * @return array{waiting: list<VenueWaitingCheckIn>, people: list<VenueAttendanceRow>, facts: array<string, VenueCandidateFacts>}
     */
    public function ofCompetition(string $competitionId): array
    {
        if (Uuid::isValid($competitionId) === false) {
            return ['waiting' => [], 'people' => [], 'facts' => []];
        }

        $competitionId = strtolower($competitionId);
        $going = CompetitionParticipantGoing::sql('cp');
        // The round stays with the substitute when their check-in is taken back
        $substituted = GetVenueReplacement::substitutedStatuses();
        $joinLink = ParticipantSource::JoinLink->value;
        $viaJoinLink = ParticipantLinkMethod::JoinLink->value;

        $people = [];

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    cp.id,
    cp.name,
    cp.checked_in_at,
    cp.player_id IS NOT NULL AS has_account,
    (
        cp.source = '{$joinLink}'
        OR cp.connected_via = '{$viaJoinLink}'
        OR EXISTS (SELECT 1 FROM online_check_in_request r WHERE r.participant_id = cp.id AND r.created_participant)
    ) AS not_on_list,
    (
        SELECT string_agg(DISTINCT substitute.name, ', ')
        FROM online_check_in_request r
        INNER JOIN competition_participant substitute ON substitute.id = r.participant_id AND substitute.deleted_at IS NULL
        WHERE r.replaces_id = cp.id AND r.status IN ({$substituted})
    ) AS replaced_by,
    (
        SELECT string_agg(DISTINCT original.name, ', ')
        FROM online_check_in_request r
        INNER JOIN competition_participant original ON original.id = r.replaces_id
        WHERE r.participant_id = cp.id AND r.status IN ({$substituted})
    ) AS instead_of,
    (
        SELECT string_agg(round.name, ', ' ORDER BY round.starts_at, round.id)
        FROM competition_participant_round entry
        INNER JOIN competition_round round ON round.id = entry.round_id
        INNER JOIN online_round online ON online.round_id = round.id
        WHERE entry.participant_id = cp.id
    ) AS rounds
FROM competition_participant cp
WHERE cp.competition_id = :competitionId
    AND {$going}
ORDER BY cp.name, cp.id
SQL,
            ['competitionId' => $competitionId],
        );

        foreach ($rows as $row) {
            /** @var array{id: string, name: string, checked_in_at: null|string, has_account: bool, not_on_list: bool, replaced_by: null|string, instead_of: null|string, rounds: null|string} $row */
            $people[] = new VenueAttendanceRow(
                participantId: strtolower($row['id']),
                name: $row['name'],
                checkedInAt: $row['checked_in_at'] !== null ? new DateTimeImmutable($row['checked_in_at']) : null,
                hasAccount: (bool) $row['has_account'],
                notOnList: (bool) $row['not_on_list'],
                replacedBy: $row['replaced_by'],
                insteadOf: $row['instead_of'],
                rounds: $row['replaced_by'] !== null || $row['instead_of'] !== null ? $row['rounds'] : null,
            );
        }

        $pending = $this->database->fetchAllAssociative(
            // own_ids: the row a signed-in player keeps however the host lets them in (AnswerVenueCheckInRequestHandler)
            'SELECT r.id, r.typed_name, r.player_id IS NOT NULL AS signed_in, r.instead_of_name, r.created_at,
                (
                    SELECT string_agg(CAST(own.id AS text), \',\')
                    FROM competition_participant own
                    WHERE own.competition_id = r.competition_id
                        AND own.player_id = r.player_id
                        AND (r.instead_of_name IS NOT NULL OR own.source = :selfJoined)
                ) AS own_ids
             FROM online_check_in_request r
             WHERE r.competition_id = :competitionId AND r.status = :pending
             ORDER BY r.created_at, r.id',
            [
                'competitionId' => $competitionId,
                'pending' => VenueCheckInStatus::Pending->value,
                'selfJoined' => ParticipantSource::SelfJoined->value,
            ],
        );

        $waiting = [];
        $candidates = $pending === [] ? [] : $this->getVenueNameCandidates->ofCompetition($competitionId);

        foreach ($pending as $row) {
            /** @var array{id: string, typed_name: string, signed_in: bool, instead_of_name: null|string, created_at: string, own_ids: null|string} $row */
            $matches = VenueNameMatcher::matchAmong($candidates, $row['instead_of_name'] ?? $row['typed_name']);
            $ownIds = explode(',', $row['own_ids'] ?? '');
            $sameName = array_filter(
                VenueNameMatcher::matchAmong($candidates, $row['typed_name'])->exact,
                static fn (VenueNameCandidate $candidate): bool => in_array($candidate->participantId, $ownIds, true) === false,
            );
            $waiting[] = new VenueWaitingCheckIn(
                id: strtolower($row['id']),
                typedName: $row['typed_name'],
                signedIn: (bool) $row['signed_in'],
                insteadOfName: $row['instead_of_name'],
                candidates: $matches->all(),
                createdAt: new DateTimeImmutable($row['created_at']),
                nameTaken: $sameName !== [],
            );
        }

        return ['waiting' => $waiting, 'people' => $people, 'facts' => $this->factsOf($waiting, $people)];
    }

    /**
     * What tells the people a check-in may be apart ("Let in as Marie Dupont" twice): the country, the organiser's own
     * number and the rounds with the table - as the organiser entered them
     *
     * @param list<VenueWaitingCheckIn> $waiting
     * @param list<VenueAttendanceRow> $attendance
     *
     * @return array<string, VenueCandidateFacts> participant id => facts
     */
    private function factsOf(array $waiting, array $attendance): array
    {
        $ids = [];

        foreach ($waiting as $checkIn) {
            foreach ($checkIn->candidates as $candidate) {
                $ids[$candidate->participantId] = $candidate->participantId;
            }
        }

        if ($ids === []) {
            return [];
        }

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT cp.id, cp.country, cp.external_id, round.name AS round_name, COALESCE(entry.table_number, team.table_number) AS table_number
FROM competition_participant cp
LEFT JOIN competition_participant_round entry ON entry.participant_id = cp.id
LEFT JOIN competition_round round ON round.id = entry.round_id
LEFT JOIN competition_team team ON team.id = entry.team_id
WHERE cp.id IN (:ids)
ORDER BY cp.id, round.starts_at, round.id
SQL,
            ['ids' => array_values($ids)],
            ['ids' => ArrayParameterType::STRING],
        );

        $replacedBy = [];

        foreach ($attendance as $person) {
            $replacedBy[$person->participantId] = $person->isReplaced() ? $person->replacedBy : null;
        }

        $people = [];

        foreach ($rows as $row) {
            /** @var array{id: string, country: null|string, external_id: null|string, round_name: null|string, table_number: null|int} $row */
            $id = strtolower($row['id']);
            $people[$id] ??= ['country' => $row['country'], 'externalId' => $row['external_id'], 'rounds' => [], 'replacedBy' => $replacedBy[$id] ?? null];

            if ($row['round_name'] !== null) {
                $people[$id]['rounds'][] = ['name' => $row['round_name'], 'table' => $row['table_number']];
            }
        }

        return array_map(static fn (array $person): VenueCandidateFacts => new VenueCandidateFacts(
            country: CountryCode::fromCode($person['country']),
            externalId: $person['externalId'],
            rounds: $person['rounds'],
            replacedBy: $person['replacedBy'],
        ), $people);
    }
}
