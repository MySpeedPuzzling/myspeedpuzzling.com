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
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;
use SpeedPuzzling\Web\Results\VenueFormPlacements;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueNameMatcher;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\VenueTeam;

/**
 * Whom a participant plays with in the event's pair and team rounds to come - "You are in with Ben", "with
 * Ben - the organiser will confirm" or "no partner yet" on their own competition page (docs/features/online-competitions/
 * venue-parts.md §9). The organiser's names only of those they do play with, as the page's own team box shows them
 * (GetOnlineTeamMembers); before that exactly what they typed at check-in, and the same words whatever a host has to find
 * out - that one also while the round runs, until a host answered or it is over. Only for who holds the personal link. Two
 * statements for everybody of the event - always read through PartnersOfEvent, a hall asks at once.
 */
readonly final class GetPartnersAtEvent
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Everything there is to say about the rounds that are not over - also what a start ends (PartnersAtEvent::stands()), so an
     * answer kept for a moment is right on both sides of it - and who still waited for a host when one was over
     * (PartnersAtEvent::wasNeverConfirmed())
     *
     * @return array<string, list<PartnersAtEvent>> participant id => by the rounds' start - who has nothing to read is missing
     */
    public function ofCompetition(string $competitionId, DateTimeImmutable $now): array
    {
        if (Uuid::isValid($competitionId) === false) {
            return [];
        }

        $competitionId = strtolower($competitionId);
        $joined = self::joinedSql(...);
        /** @var list<array{participant_id: string, id: string, round: string, category: string, team_size: null|int, stopwatch_status: null|string, stopwatch_started_at: null|string, stopwatch_stopped_at: null|string, minutes_limit: null|int, entry_id: null|string, own_team_id: null|string, team_name: null|string, own_joined: bool, mates: null|string}> $rounds */
        $rounds = $this->database->fetchAllAssociative(
            "SELECT participant.id AS participant_id, round.id, round.name AS round, round.category, round.team_size,
                round.stopwatch_status, round.stopwatch_started_at, round.stopwatch_stopped_at, round.minutes_limit,
                own.id AS entry_id, own.team_id AS own_team_id, team.name AS team_name, {$joined('participant')} AS own_joined,
                json_agg(json_build_object('id', person.id, 'name', person.name, 'joined', {$joined('person')}) ORDER BY person.name) FILTER (WHERE person.id IS NOT NULL) AS mates
             FROM competition_participant participant
             INNER JOIN competition_round round ON round.competition_id = participant.competition_id
             INNER JOIN online_round online ON online.round_id = round.id
             LEFT JOIN competition_participant_round own ON own.participant_id = participant.id AND own.round_id = round.id
             LEFT JOIN competition_team team ON team.id = own.team_id
             LEFT JOIN competition_participant_round mate ON mate.team_id = own.team_id AND mate.id <> own.id
             LEFT JOIN competition_participant person ON person.id = mate.participant_id AND person.deleted_at IS NULL
             WHERE participant.competition_id = :id
                AND participant.deleted_at IS NULL
                AND round.category <> :solo
             GROUP BY participant.id, round.id, own.id, team.id
             ORDER BY round.starts_at, round.id",
            ['id' => $competitionId, 'solo' => RoundCategory::Solo->value],
        );

        if ($rounds === []) {
            return [];
        }

        $records = $this->records($competitionId);
        $typedBy = self::typedBy($records);
        $placements = VenueFormPlacements::from(array_map(GetVenueFormPlacements::checkIn(...), $records));
        $partners = [];
        $nowMs = RoundClock::milliseconds($now);
        $add = static function (string $participantId, PartnersAtEvent $line) use (&$partners, $nowMs): void {
            if ($line->stands($nowMs) || $line->wasNeverConfirmed($nowMs)) {
                $partners[$participantId][] = $line;
            }
        };

        foreach ($rounds as $row) {
            $participantId = strtolower($row['participant_id']);
            $typed = $typedBy[$participantId] ?? ['toConfirm' => [], 'nobody' => [], 'named' => []];
            $roundId = strtolower($row['id']);
            /** @var list<array{id: string, name: string, joined: bool}> $others */
            $others = $row['mates'] !== null ? json_decode($row['mates'], true, flags: JSON_THROW_ON_ERROR) : [];
            $mates = array_column($others, 'name');
            $teamId = $row['own_team_id'] ?? '';
            $isByAForm = $placements->whoPutTogether($participantId, array_column($others, 'id'), $teamId) !== null;
            $toConfirm = $typed['toConfirm'][$roundId] ?? null;
            $moments = PartnersAtEvent::momentsOf(RoundClock::fromStopwatch(
                $row['stopwatch_status'],
                self::moment($row['stopwatch_started_at']),
                self::moment($row['stopwatch_stopped_at']),
                $row['minutes_limit'] ?? 0,
                $now,
            ));

            $question = $toConfirm === null ? null : VenuePartnerQuestion::of($toConfirm, $mates, RoundCategory::from($row['category']), $row['team_size'], $isByAForm, mayMove: true);

            // Their own word against a form's: only what they said, until the round begins
            if ($mates !== [] && $question !== VenuePartnerQuestion::MOVE) {
                // Somebody else than they typed, and surely by the organiser - a pair that came by the join link is none
                $isByOrganiser = $isByAForm === false
                    && isset($typed['named'][$roundId])
                    && ($placements->isByHost($participantId, $teamId) || ($row['own_joined'] === false && in_array(true, array_column($others, 'joined'), true) === false))
                    && self::namesNobodyLike($typed['named'][$roundId], $mates);
                $add($participantId, new PartnersAtEvent($roundId, $row['round'], $isByOrganiser ? PartnersAtEvent::BY_ORGANISER : PartnersAtEvent::WITH, implode(', ', $mates), $moments[0], $moments[1], teamName: self::anotherName($typed['named'][$roundId] ?? null, $row['team_name'])));
            }

            if ($toConfirm !== null && $question !== null) {
                $names = array_map(static fn (OnlineJoinMember $member): string => $member->name, $toConfirm->members);
                $add($participantId, new PartnersAtEvent($roundId, $row['round'], PartnersAtEvent::TO_CONFIRM, implode(', ', array_filter(
                    $names,
                    static fn (string $name): bool => $name !== '' && VenuePartnerQuestion::isAmong($name, $mates) === false,
                )), $moments[0], $moments[1], untilTheEnd: $question === VenuePartnerQuestion::JOIN));
            } elseif ($mates === [] && $row['entry_id'] !== null && $row['own_team_id'] === null) {
                // In the round with nobody, whoever entered them: a host can put them in a pair until it is over
                $add($participantId, new PartnersAtEvent($roundId, $row['round'], PartnersAtEvent::NOBODY, '', $moments[0], $moments[1], untilTheEnd: true));
            } elseif ($mates === [] && isset($typed['nobody'][$roundId])) {
                $add($participantId, new PartnersAtEvent($roundId, $row['round'], PartnersAtEvent::NOBODY, '', ...$moments));
            }
        }

        return $partners;
    }

    /**
     * Who plays with whom, for the attendance view
     *
     * @param list<string> $participantIds
     *
     * @return array<string, array<string, array{team: string, names: array<string, string>}>> participant id => round id => their
     *     pair/team and the others in it, id => name
     */
    public function matesOf(array $participantIds): array
    {
        if ($participantIds === []) {
            return [];
        }

        /** @var list<array{participant_id: string, round_id: string, team_id: string, id: string, name: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            'SELECT own.participant_id, own.round_id, own.team_id, person.id, person.name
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
            $of = strtolower($row['participant_id']);
            $round = strtolower($row['round_id']);
            $mates[$of][$round] ??= ['team' => strtolower($row['team_id']), 'names' => []];
            $mates[$of][$round]['names'][strtolower($row['id'])] = $row['name'];
        }

        return $mates;
    }

    /**
     * The check-ins that let somebody in and said something about partners, the earliest first
     *
     * @return list<array{participant_id: string, name: string, teams: string, partners_to_confirm: string, came_with: string}>
     */
    private function records(string $competitionId): array
    {
        /** @var list<array{participant_id: string, name: string, teams: string, partners_to_confirm: string, came_with: string}> $records */
        $records = $this->database->fetchAllAssociative(
            "SELECT request.participant_id, person.name, request.teams, request.partners_to_confirm, request.came_with
             FROM online_check_in_request request
             INNER JOIN competition_participant person ON person.id = request.participant_id
             WHERE request.competition_id = :id AND request.status IN (:in) AND request.teams <> '[]'
             ORDER BY request.created_at, request.id",
            ['id' => $competitionId, 'in' => [VenueCheckInStatus::Admitted->value, VenueCheckInStatus::Accepted->value]],
            ['in' => ArrayParameterType::STRING],
        );

        return $records;
    }

    /**
     * What they said about their partners at check-in, the last word about a round (OnlineCheckInRequest::answeredAgain()
     * takes the earlier ones back)
     *
     * @param list<array{participant_id: string, teams: string, partners_to_confirm: string, ...}> $records
     *
     * @return array<string, array{toConfirm: array<string, VenueTeam>, nobody: array<string, true>, named: array<string, VenueTeam>}> by participant id
     */
    private static function typedBy(array $records): array
    {
        $typed = [];

        foreach ($records as $record) {
            $typed[strtolower($record['participant_id'])] ??= ['toConfirm' => [], 'nobody' => [], 'named' => []];
            $of = &$typed[strtolower($record['participant_id'])];
            /** @var list<string> $open */
            $open = json_decode($record['partners_to_confirm'], true, flags: JSON_THROW_ON_ERROR);

            foreach (VenueTeam::listFrom(json_decode($record['teams'], true, flags: JSON_THROW_ON_ERROR)) as $team) {
                $of['named'][$team->roundId] = $team;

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

    /**
     * What the pair/team is called where they had typed another name: the first one typed stays
     */
    private static function anotherName(null|VenueTeam $typed, null|string $name): null|string
    {
        return $typed?->teamName === null || $name === null || VenueNameMatcher::areSame($typed->teamName, $name) ? null : $name;
    }

    /**
     * They typed somebody, and nobody they play with is called anything like it
     *
     * @param list<string> $mates
     */
    private static function namesNobodyLike(VenueTeam $team, array $mates): bool
    {
        $names = array_filter(array_map(static fn (OnlineJoinMember $member): string => $member->name, $team->members), static fn (string $name): bool => $name !== '');

        return $names !== [] && array_all($names, static fn (string $name): bool => array_all(
            $mates,
            static fn (string $mate): bool => VenueNameMatcher::areSame($name, $mate) === false && VenueNameMatcher::areSimilar($name, $mate) === false,
        ));
    }

    /**
     * Whether somebody came by the join link (or a check-in of nobody on the list) - a pair of such people need not be the
     * organiser's
     */
    private static function joinedSql(string $alias): string
    {
        return sprintf("(%1\$s.source = '%2\$s' OR COALESCE(%1\$s.connected_via = '%3\$s', false))", $alias, ParticipantSource::JoinLink->value, ParticipantLinkMethod::JoinLink->value);
    }

    private static function moment(null|string $utc): null|DateTimeImmutable
    {
        return $utc === null ? null : new DateTimeImmutable($utc, new \DateTimeZone('UTC'));
    }
}
