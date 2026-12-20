<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\PartnersAtEvent;
use SpeedPuzzling\Web\Services\OnlineVenue\VenuePartnerQuestion;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;
use SpeedPuzzling\Web\Value\VenueTeam;

/**
 * Whom a participant plays with in the event's pair and team rounds that have not started - "You are in with Ben", "with
 * Ben - the organiser will confirm" or "no partner yet" on their own competition page (docs/features/online-competitions/
 * venue-parts.md §9). The organiser's names only of those they do play with, as the page's own team box shows them
 * (GetOnlineTeamMembers); before that exactly what they typed at check-in, and the same words whatever a host has to find
 * out. Only for who holds the personal link. Two statements, for one person as for everybody of the event (a hall reads the
 * latter through PartnersOfEvent).
 */
readonly final class GetPartnersAtEvent
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<PartnersAtEvent> by the rounds' start
     */
    public function ofParticipant(string $participantId, DateTimeImmutable $now): array
    {
        if (Uuid::isValid($participantId) === false) {
            return [];
        }

        return $this->read('participant.id = :id', 'request.participant_id = :id', $participantId, $now)[strtolower($participantId)] ?? [];
    }

    /**
     * @return array<string, list<PartnersAtEvent>> participant id => by the rounds' start - who has nothing to read is missing
     */
    public function ofCompetition(string $competitionId, DateTimeImmutable $now): array
    {
        return Uuid::isValid($competitionId)
            ? $this->read('participant.competition_id = :id AND participant.deleted_at IS NULL', 'request.competition_id = :id', $competitionId, $now)
            : [];
    }

    /**
     * @param string $whose    which participants, `participant` and `:id`
     * @param string $recordsOf their check-ins, `request` and `:id`
     *
     * @return array<string, list<PartnersAtEvent>>
     */
    private function read(string $whose, string $recordsOf, string $id, DateTimeImmutable $now): array
    {
        $id = strtolower($id);
        /** @var list<array{participant_id: string, id: string, round: string, category: string, team_size: null|int, mates: null|string}> $rounds */
        $rounds = $this->database->fetchAllAssociative(
            "SELECT participant.id AS participant_id, round.id, round.name AS round, round.category, round.team_size, json_agg(person.name ORDER BY person.name) FILTER (WHERE person.id IS NOT NULL) AS mates
             FROM competition_participant participant
             INNER JOIN competition_round round ON round.competition_id = participant.competition_id
             INNER JOIN online_round online ON online.round_id = round.id
             LEFT JOIN competition_participant_round own ON own.participant_id = participant.id AND own.round_id = round.id
             LEFT JOIN competition_participant_round mate ON mate.team_id = own.team_id AND mate.id <> own.id
             LEFT JOIN competition_participant person ON person.id = mate.participant_id AND person.deleted_at IS NULL
             WHERE {$whose}
                AND round.category <> :solo
                AND (round.stopwatch_started_at IS NULL OR round.stopwatch_started_at > CAST(:now AS timestamp))
                AND round.stopwatch_status IS DISTINCT FROM :stopped
             GROUP BY participant.id, round.id
             ORDER BY round.starts_at, round.id",
            [
                'id' => $id,
                'solo' => RoundCategory::Solo->value,
                'stopped' => RoundStopwatchStatus::STOPPED,
                'now' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ],
        );

        if ($rounds === []) {
            return [];
        }

        $typedBy = $this->typedBy($recordsOf, $id);
        $partners = [];

        foreach ($rounds as $row) {
            $participantId = strtolower($row['participant_id']);
            $typed = $typedBy[$participantId] ?? ['toConfirm' => [], 'nobody' => []];
            $roundId = strtolower($row['id']);
            /** @var list<string> $mates */
            $mates = $row['mates'] !== null ? json_decode($row['mates'], true, flags: JSON_THROW_ON_ERROR) : [];
            $toConfirm = $typed['toConfirm'][$roundId] ?? null;

            if ($mates !== []) {
                $partners[$participantId][] = new PartnersAtEvent($roundId, $row['round'], PartnersAtEvent::WITH, implode(', ', $mates));
            }

            if ($toConfirm !== null && VenuePartnerQuestion::isOpen($toConfirm, $mates, RoundCategory::from($row['category']), $row['team_size'])) {
                $names = array_map(static fn (OnlineJoinMember $member): string => $member->name, $toConfirm->members);
                $partners[$participantId][] = new PartnersAtEvent($roundId, $row['round'], PartnersAtEvent::TO_CONFIRM, implode(', ', array_filter(
                    $names,
                    static fn (string $name): bool => $name !== '' && VenuePartnerQuestion::isAmong($name, $mates) === false,
                )));
            } elseif ($mates === [] && isset($typed['nobody'][$roundId])) {
                $partners[$participantId][] = new PartnersAtEvent($roundId, $row['round'], PartnersAtEvent::NOBODY, '');
            }
        }

        return $partners;
    }

    /**
     * Who plays with whom, for the attendance view
     *
     * @param list<string> $participantIds
     *
     * @return array<string, array<string, list<string>>> participant id => round id => the others' names
     */
    public function matesOf(array $participantIds): array
    {
        if ($participantIds === []) {
            return [];
        }

        /** @var list<array{participant_id: string, round_id: string, name: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            'SELECT own.participant_id, own.round_id, person.name
             FROM competition_participant_round own
             INNER JOIN competition_participant_round mate ON mate.team_id = own.team_id AND mate.id <> own.id
             INNER JOIN competition_participant person ON person.id = mate.participant_id AND person.deleted_at IS NULL
             WHERE own.participant_id IN (:ids)
             ORDER BY person.name, person.id',
            ['ids' => $participantIds],
            ['ids' => ArrayParameterType::STRING],
        );
        $mates = [];

        foreach ($rows as $row) {
            $mates[strtolower($row['participant_id'])][strtolower($row['round_id'])][] = $row['name'];
        }

        return $mates;
    }

    /**
     * What they said about their partners at check-in, the last word about a round (OnlineCheckInRequest::answeredAgain()
     * takes the earlier ones back)
     *
     * @return array<string, array{toConfirm: array<string, VenueTeam>, nobody: array<string, true>}> by participant id
     */
    private function typedBy(string $recordsOf, string $id): array
    {
        /** @var list<array{participant_id: string, teams: string, partners_to_confirm: string}> $records */
        $records = $this->database->fetchAllAssociative(
            "SELECT request.participant_id, request.teams, request.partners_to_confirm
             FROM online_check_in_request request
             WHERE {$recordsOf} AND request.participant_id IS NOT NULL AND request.status IN (:in) AND request.teams <> '[]'
             ORDER BY request.created_at, request.id",
            ['id' => $id, 'in' => [VenueCheckInStatus::Admitted->value, VenueCheckInStatus::Accepted->value]],
            ['in' => ArrayParameterType::STRING],
        );
        $typed = [];

        foreach ($records as $record) {
            $typed[strtolower($record['participant_id'])] ??= ['toConfirm' => [], 'nobody' => []];
            $of = &$typed[strtolower($record['participant_id'])];
            /** @var list<string> $open */
            $open = json_decode($record['partners_to_confirm'], true, flags: JSON_THROW_ON_ERROR);

            foreach (VenueTeam::listFrom(json_decode($record['teams'], true, flags: JSON_THROW_ON_ERROR)) as $team) {
                if (in_array($team->roundId, $open, true)) {
                    $of['toConfirm'][$team->roundId] = $team;
                } elseif ($team->later) {
                    $of['nobody'][$team->roundId] = true;
                }
            }

            unset($of);
        }

        return $typed;
    }
}
