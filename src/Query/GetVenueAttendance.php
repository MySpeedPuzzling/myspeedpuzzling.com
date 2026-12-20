<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\VenueAttendanceRow;
use SpeedPuzzling\Web\Results\VenueCandidateFacts;
use SpeedPuzzling\Web\Results\VenueNameCandidate;
use SpeedPuzzling\Web\Results\VenueNamedPartner;
use SpeedPuzzling\Web\Results\VenueWaitingCheckIn;
use SpeedPuzzling\Web\Results\VenueWaitingTeam;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueNameMatcher;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTeamPlanner;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;
use SpeedPuzzling\Web\Value\VenueTeam;

/**
 * The hosts' attendance view of an event at the online venue (docs/features/online-competitions/venue.md §3) - organiser
 * tooling behind ONLINE_ROUNDS_MANAGE: the check-ins waiting for an answer (each with the participants its name may be,
 * VenueNameMatcher), and every person going with their arrival (`checkedInAt`). Organiser names only, a linked account is
 * a mark - no profile's identity, so nothing to withhold. Pairs and teams (venue-parts.md §9): whom a waiting person named
 * and who that may be, who "came with" somebody, who is here without a partner. Two statements, two more while somebody
 * waits, and the rounds' names when partners were named.
 */
readonly final class GetVenueAttendance
{
    public function __construct(
        private Connection $database,
        private GetVenueNameCandidates $getVenueNameCandidates,
        private ClockInterface $clock,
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
        $solo = RoundCategory::Solo->value;
        $stopped = RoundStopwatchStatus::STOPPED;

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
    ) AS rounds,
    (
        SELECT json_agg(json_build_object('id', round.id, 'name', round.name, 'startsAt', round.starts_at) ORDER BY round.starts_at, round.id)
        FROM competition_round round
        INNER JOIN online_round online ON online.round_id = round.id
        WHERE round.competition_id = cp.competition_id
            AND round.category <> '{$solo}'
            AND (round.stopwatch_started_at IS NULL OR round.stopwatch_started_at > CAST(:now AS timestamp))
            AND round.stopwatch_status IS DISTINCT FROM '{$stopped}'
            AND NOT EXISTS (
                SELECT 1
                FROM competition_participant_round entry
                INNER JOIN competition_participant_round mate ON mate.team_id = entry.team_id AND mate.id <> entry.id
                INNER JOIN competition_participant person ON person.id = mate.participant_id AND person.deleted_at IS NULL
                WHERE entry.participant_id = cp.id AND entry.round_id = round.id
            )
    ) AS without_partner
FROM competition_participant cp
WHERE cp.competition_id = :competitionId
    AND {$going}
ORDER BY cp.name, cp.id
SQL,
            ['competitionId' => $competitionId, 'now' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        );

        $checkIns = $this->checkIns($competitionId);
        $cameWith = self::cameWith($checkIns, $rows);

        foreach ($rows as $row) {
            /** @var array{id: string, name: string, checked_in_at: null|string, has_account: bool, not_on_list: bool, replaced_by: null|string, instead_of: null|string, rounds: null|string, without_partner: null|string} $row */
            /** @var list<array{id: string, name: string, startsAt: string}> $withoutPartner */
            $withoutPartner = $row['without_partner'] !== null ? json_decode($row['without_partner'], true, flags: JSON_THROW_ON_ERROR) : [];
            $people[] = new VenueAttendanceRow(
                participantId: strtolower($row['id']),
                name: $row['name'],
                checkedInAt: $row['checked_in_at'] !== null ? new DateTimeImmutable($row['checked_in_at']) : null,
                hasAccount: (bool) $row['has_account'],
                notOnList: (bool) $row['not_on_list'],
                replacedBy: $row['replaced_by'],
                insteadOf: $row['instead_of'],
                rounds: $row['replaced_by'] !== null || $row['instead_of'] !== null ? $row['rounds'] : null,
                cameWith: $row['checked_in_at'] === null ? ($cameWith[strtolower($row['id'])] ?? null) : null,
                withoutPartner: $withoutPartner,
            );
        }

        $pending = array_filter($checkIns, static fn (array $row): bool => $row['status'] === VenueCheckInStatus::Pending->value);
        $waiting = [];
        $candidates = $pending === [] ? [] : $this->getVenueNameCandidates->ofCompetition($competitionId);
        $roundNames = array_any($pending, static fn (array $row): bool => $row['teams'] !== '[]') ? $this->roundsStillToCome($competitionId) : [];

        foreach ($pending as $row) {
            $matches = VenueNameMatcher::matchAmong($candidates, $row['instead_of_name'] ?? $row['typed_name']);
            $mayBe = $matches->all();
            // The one the check-in found, whatever the organiser calls them (a signed-in player's own row)
            $found = $row['instead_of_name'] === null ? strtolower($row['participant_id'] ?? '') : '';

            if ($found !== '' && array_any($mayBe, static fn (VenueNameCandidate $candidate): bool => $candidate->participantId === $found) === false) {
                $person = array_find($candidates, static fn (array $person): bool => $person['id'] === $found);
                $mayBe = $person !== null ? [new VenueNameCandidate($person['id'], $person['name'], $person['linked'], $person['used'], $person['going']), ...$mayBe] : $mayBe;
            }

            $single = array_find($mayBe, static fn (VenueNameCandidate $candidate): bool => $candidate->participantId === $found);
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
                candidates: $mayBe,
                createdAt: new DateTimeImmutable($row['created_at']),
                nameTaken: $sameName !== [],
                teams: self::teamsOf($row['teams'], $roundNames, $candidates),
                suggested: match (true) {
                    $mayBe === [] => VenueTeamPlanner::NEW_PERSON,
                    $single !== null && ($single->linked === false || $row['signed_in']) => $single->participantId,
                    default => null,
                },
            );
        }

        return ['waiting' => $waiting, 'people' => $people, 'facts' => $this->factsOf($waiting, $people)];
    }

    /**
     * The check-ins waiting, and those that brought partners along
     *
     * @return list<array{id: string, status: string, participant_id: null|string, came_with: string, teams: string, typed_name: string, signed_in: bool, instead_of_name: null|string, created_at: string, own_ids: null|string}>
     */
    private function checkIns(string $competitionId): array
    {
        /** @var list<array{id: string, status: string, participant_id: null|string, came_with: string, teams: string, typed_name: string, signed_in: bool, instead_of_name: null|string, created_at: string, own_ids: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            // own_ids: the row a signed-in player keeps however the host lets them in (AnswerVenueCheckInRequestHandler)
            'SELECT r.id, r.status, r.participant_id, r.came_with, r.teams, r.typed_name, r.player_id IS NOT NULL AS signed_in, r.instead_of_name, r.created_at,
                (
                    SELECT string_agg(CAST(own.id AS text), \',\')
                    FROM competition_participant own
                    WHERE own.competition_id = r.competition_id
                        AND own.player_id = r.player_id
                        AND (r.instead_of_name IS NOT NULL OR own.source = :selfJoined)
                ) AS own_ids
             FROM online_check_in_request r
             WHERE r.competition_id = :competitionId
                AND (r.status = :pending OR (r.status IN (:admitted, :accepted) AND r.came_with <> \'[]\'))
             ORDER BY r.created_at, r.id',
            [
                'competitionId' => $competitionId,
                'pending' => VenueCheckInStatus::Pending->value,
                'admitted' => VenueCheckInStatus::Admitted->value,
                'accepted' => VenueCheckInStatus::Accepted->value,
                'selfJoined' => ParticipantSource::SelfJoined->value,
            ],
        );

        return $rows;
    }

    /**
     * Who brought whom along (OnlineCheckInRequest::$cameWith)
     *
     * @param list<array{status: string, participant_id: null|string, came_with: string, ...}> $checkIns
     * @param list<array<string, mixed>> $people
     *
     * @return array<string, string> participant id => the name of who checked in
     */
    private static function cameWith(array $checkIns, array $people): array
    {
        $names = array_column($people, 'name', 'id');
        $cameWith = [];

        foreach ($checkIns as $checkIn) {
            $by = $names[$checkIn['participant_id'] ?? ''] ?? null;

            if ($checkIn['status'] === VenueCheckInStatus::Pending->value || is_string($by) === false) {
                continue;
            }

            /** @var list<array{participants: list<array{id: string}>}> $rounds */
            $rounds = json_decode($checkIn['came_with'], true, flags: JSON_THROW_ON_ERROR);

            foreach ($rounds as $round) {
                foreach ($round['participants'] as $participant) {
                    $cameWith[$participant['id']] = $by;
                }
            }
        }

        return $cameWith;
    }

    /**
     * @return array<string, string> round id => name, the event's pair and team rounds that have not started
     */
    private function roundsStillToCome(string $competitionId): array
    {
        /** @var array<string, string> $rounds */
        $rounds = $this->database->fetchAllKeyValue(
            "SELECT round.id, round.name
             FROM competition_round round
             INNER JOIN online_round online ON online.round_id = round.id
             WHERE round.competition_id = :competitionId
                AND round.category <> :solo
                AND (round.stopwatch_started_at IS NULL OR round.stopwatch_started_at > CAST(:now AS timestamp))
                AND round.stopwatch_status IS DISTINCT FROM :stopped",
            [
                'competitionId' => $competitionId,
                'solo' => RoundCategory::Solo->value,
                'stopped' => RoundStopwatchStatus::STOPPED,
                'now' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ],
        );

        return array_change_key_case($rounds);
    }

    /**
     * @param array<string, string> $roundNames
     * @param list<array{id: string, name: string, linked: bool, used: bool, going: bool}> $candidates
     *
     * @return list<VenueWaitingTeam>
     */
    private static function teamsOf(string $stored, array $roundNames, array $candidates): array
    {
        $teams = [];

        foreach ($roundNames === [] ? [] : VenueTeam::listFrom(json_decode($stored, true)) as $team) {
            if (isset($roundNames[$team->roundId]) === false) {
                continue;
            }

            $partners = [];

            foreach ($team->members as $index => $member) {
                // A deleted account took its name along
                if ($member->name === '') {
                    continue;
                }

                $matches = VenueNameMatcher::matchAmong($candidates, $member->name);
                $partners[$index] = new VenueNamedPartner(
                    name: $member->name,
                    candidates: $matches->all(),
                    suggested: match (true) {
                        $matches->isEmpty() => VenueTeamPlanner::NEW_PERSON,
                        $matches->similar === [] => $matches->single()?->participantId,
                        default => null,
                    },
                    nameTaken: $matches->exact !== [],
                );
            }

            if ($partners !== []) {
                $teams[] = new VenueWaitingTeam($team->roundId, $roundNames[$team->roundId], $team->teamName, $partners);
            }
        }

        return $teams;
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

            foreach ($checkIn->teams as $team) {
                foreach ($team->partners as $partner) {
                    foreach ($partner->candidates as $candidate) {
                        $ids[$candidate->participantId] = $candidate->participantId;
                    }
                }
            }
        }

        if ($ids === []) {
            return [];
        }

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT cp.id, cp.country, cp.external_id, round.name AS round_name, COALESCE(entry.table_number, team.table_number) AS table_number,
    (
        SELECT string_agg(person.name, ', ' ORDER BY person.name)
        FROM competition_participant_round mate
        INNER JOIN competition_participant person ON person.id = mate.participant_id AND person.deleted_at IS NULL
        WHERE mate.team_id = entry.team_id AND mate.id <> entry.id
    ) AS plays_with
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
            /** @var array{id: string, country: null|string, external_id: null|string, round_name: null|string, table_number: null|int, plays_with: null|string} $row */
            $id = strtolower($row['id']);
            $people[$id] ??= ['country' => $row['country'], 'externalId' => $row['external_id'], 'rounds' => [], 'replacedBy' => $replacedBy[$id] ?? null];

            if ($row['round_name'] !== null) {
                $people[$id]['rounds'][] = ['name' => $row['round_name'], 'table' => $row['table_number'], 'with' => $row['plays_with']];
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
