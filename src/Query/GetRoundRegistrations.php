<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Collator;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\PersonsRounds;
use SpeedPuzzling\Web\Results\RoundPayment;
use SpeedPuzzling\Web\Results\RoundRegistrant;
use SpeedPuzzling\Web\Results\RoundPayments;
use SpeedPuzzling\Web\Services\OfficialResultsGuard;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RoundRegistrationState;

/**
 * Who holds a place in the rounds of an event and who waits for one (docs/features/competitions-management/
 * registration.md "Per round"), with what pays for each place (RoundPayments). Removed people are not here. Names are the
 * organiser's record: `ofRound()` and `ofCompetition()` are for the organiser's pages only, `ofParticipant()` for the
 * person themselves.
 */
readonly final class GetRoundRegistrations
{
    public function __construct(
        private Connection $database,
        private GetRegisteredTeams $getRegisteredTeams,
    ) {
    }

    /**
     * @return list<RoundRegistrant> places by name first, then the waitlist in its order
     */
    public function ofRound(string $competitionId, string $roundId): array
    {
        if (Uuid::isValid($roundId) === false) {
            return [];
        }

        $registrants = [];

        foreach ($this->read($competitionId, roundId: strtolower($roundId)) as $person) {
            foreach ($person->rounds as $registrant) {
                if ($registrant->roundId === strtolower($roundId)) {
                    $registrants[] = $registrant;
                }
            }
        }

        $collator = new Collator('en');

        usort($registrants, static fn (RoundRegistrant $one, RoundRegistrant $other): int => ($one->waitlistPosition ?? 0) <=> ($other->waitlistPosition ?? 0)
            ?: (int) $collator->compare($one->name, $other->name)
            ?: $one->participantId <=> $other->participantId);

        return $registrants;
    }

    public function ofParticipant(string $competitionId, string $participantId): PersonsRounds
    {
        $participantId = strtolower($participantId);

        return $this->read($competitionId, participantId: $participantId)[$participantId] ?? new PersonsRounds();
    }

    /**
     * @return array<string, PersonsRounds> participant id => what they have - people with a place, a wait or a payment
     */
    public function ofCompetition(string $competitionId): array
    {
        return $this->read($competitionId);
    }

    /**
     * People who paid for some of their places only - with the choice switched off the event counts them as not paid
     * (RoundRegistrations::handBackToEvent())
     */
    public function countPartlyPaid(string $competitionId): int
    {
        return count(array_filter($this->ofCompetition($competitionId), static fn (PersonsRounds $person): bool => $person->isPartlyPaid()));
    }

    /**
     * The number in the round's queue of somebody who asked then
     */
    public function positionOf(string $roundId, DateTimeImmutable $askedAt): int
    {
        $isWaiting = RoundRegistrationState::sqlIsWaiting('crr', 'cp');
        $before = $this->database->fetchOne(
            <<<SQL
SELECT COUNT(*)
FROM competition_round_registration crr
INNER JOIN competition_participant cp ON cp.id = crr.participant_id
WHERE crr.round_id = :roundId AND {$isWaiting} AND crr.waiting_since < CAST(:askedAt AS timestamp)
SQL,
            ['roundId' => $roundId, 'askedAt' => $askedAt->format('Y-m-d H:i:s')],
        );

        return (is_numeric($before) ? (int) $before : 0) + 1;
    }

    /**
     * @return array<string, PersonsRounds> with $roundId everybody of that round, with all their rounds: what pays for one
     *     place depends on the others
     */
    private function read(string $competitionId, null|string $roundId = null, null|string $participantId = null): array
    {
        $going = CompetitionParticipantGoing::sql('cp');
        $isWaiting = RoundRegistrationState::sqlIsWaiting('crr', 'cp');
        $waitlisted = RegistrationStatus::Waitlisted->value;
        $holdsOfficialData = OfficialResultsGuard::sqlEntryHoldsOfficialData('cpr');
        $teamHoldsOfficialData = OfficialResultsGuard::sqlEntryHoldsOfficialData('ct');
        $selfJoined = ParticipantSource::SelfJoined->value;
        $parameters = ['competitionId' => $competitionId];
        $person = '';

        if ($roundId !== null) {
            $person = <<<SQL
AND cp.id IN (
    SELECT entered.participant_id FROM competition_participant_round entered WHERE entered.round_id = :roundId
    UNION
    SELECT asked.participant_id FROM competition_round_registration asked WHERE asked.round_id = :roundId
)
SQL;
            $parameters['roundId'] = $roundId;
        }

        // The place in the queue, counted over the whole round in one pass ...
        $position = 'ROW_NUMBER() OVER (PARTITION BY cr.id, cpr.id IS NULL ORDER BY crr.waiting_since, crr.id)';

        // ... or for one person: who waits in their rounds before them - the other people of the event are not read
        if ($participantId !== null) {
            $isAhead = RoundRegistrationState::sqlIsWaiting('ahead', 'ahead_person');
            $position = <<<SQL
(
                SELECT COUNT(*) + 1
                FROM competition_round_registration ahead
                INNER JOIN competition_participant ahead_person ON ahead_person.id = ahead.participant_id
                WHERE ahead.round_id = cr.id AND {$isAhead} AND (ahead.waiting_since, ahead.id) < (crr.waiting_since, crr.id)
            )
SQL;
            $person = 'AND cp.id = :participantId';
            $parameters['participantId'] = $participantId;
        }

        /** @var list<array{participant_id: string, round_id: string, name: string, country: null|string, entry_id: null|string, registered_at: null|string, checked_in_at: null|string, waitlist_position: null|int, division: null|string, team_name: null|string, registers_whole_teams: bool, team_id: null|string, is_own_choice: bool, is_fixed: bool, is_self_joined: bool, has_no_spot: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT registrant.*
FROM (
    SELECT
        cp.id AS participant_id,
        cr.id AS round_id,
        cr.starts_at,
        cr.name AS round_name,
        cp.name,
        cp.country,
        cpr.id AS entry_id,
        crr.registered_at,
        crr.checked_in_at,
        CASE WHEN cpr.id IS NULL THEN {$position} END AS waitlist_position,
        COALESCE(team_division.name, entry_division.name, asked_division.name) AS division,
        ct.name AS team_name,
        cr.registers_whole_teams,
        cpr.team_id,
        (cp.source = '{$selfJoined}' OR crr.registered_at IS NOT NULL) AS is_own_choice,
        cp.source = '{$selfJoined}' AS is_self_joined,
        COALESCE(cp.registration_status = '{$waitlisted}', false) AS has_no_spot,
        -- In a pair or team, with a recorded result or an online record: the organiser's to change. A whole pair or team is
        -- its captain's
        (cpr.id IS NOT NULL AND (
            (cpr.team_id IS NOT NULL AND (
                NOT cr.registers_whole_teams
                OR {$teamHoldsOfficialData}
                OR NOT EXISTS (SELECT 1 FROM competition_team_registration led WHERE led.team_id = cpr.team_id AND led.captain_id = cp.id)
            ))
            OR {$holdsOfficialData}
            OR EXISTS (SELECT 1 FROM online_entry oe WHERE oe.entry_id = cpr.id)
        )) AS is_fixed
    FROM competition_participant cp
    INNER JOIN competition_round cr ON cr.competition_id = cp.competition_id
    LEFT JOIN competition_participant_round cpr ON cpr.participant_id = cp.id AND cpr.round_id = cr.id
    LEFT JOIN competition_round_registration crr ON crr.participant_id = cp.id AND crr.round_id = cr.id
    LEFT JOIN competition_team ct ON ct.id = cpr.team_id
    LEFT JOIN competition_division entry_division ON entry_division.id = cpr.division_id
    LEFT JOIN competition_division team_division ON team_division.id = ct.division_id
    LEFT JOIN competition_division asked_division ON asked_division.id = crr.division_id
    WHERE cp.competition_id = :competitionId
        {$person}
        AND ((cpr.id IS NOT NULL AND {$going}) OR {$isWaiting})
) AS registrant
ORDER BY registrant.starts_at, registrant.round_name, registrant.round_id, registrant.waitlist_position NULLS FIRST, registrant.name, registrant.participant_id
SQL,
            $parameters,
        );

        $payments = $this->payments($person, $parameters);
        $teams = $this->getRegisteredTeams->ofRounds(array_values(array_unique(array_column(array_filter($rows, static fn (array $row): bool => $row['registers_whole_teams']), 'round_id'))));
        $places = [];
        $inWholeTeams = [];

        foreach ($rows as $row) {
            if ($row['registers_whole_teams'] && $row['team_id'] !== null) {
                $inWholeTeams[strtolower($row['participant_id'])][] = strtolower($row['round_id']);
            } elseif ($row['entry_id'] !== null) {
                $places[strtolower($row['participant_id'])][strtolower($row['round_id'])] = $row['entry_id'];
            }
        }

        $paid = [];

        foreach ($payments as $personId => $theirs) {
            $entries = $places[$personId] ?? [];
            // Time-ordered ids: the place they got first first
            asort($entries);
            $paid[$personId] = RoundPayments::of(array_keys($entries), $theirs, $inWholeTeams[$personId] ?? []);
        }

        $rounds = array_fill_keys(array_keys($payments), []);

        foreach ($rows as $row) {
            $personId = strtolower($row['participant_id']);
            $round = strtolower($row['round_id']);
            $rounds[$personId][$round] = new RoundRegistrant(
                participantId: $personId,
                roundId: $round,
                name: $row['name'],
                country: CountryCode::fromCode($row['country']),
                registeredAt: self::date($row['registered_at']),
                payment: $row['entry_id'] !== null ? ($paid[$personId] ?? null)?->ofPlaces[$round] ?? null : null,
                checkedInAt: self::date($row['checked_in_at']),
                waitlistPosition: $row['waitlist_position'],
                division: $row['division'],
                teamName: $row['team_name'],
                isOwnChoice: $row['is_own_choice'],
                isFixed: $row['is_fixed'],
                isOnlyWaiting: $row['is_self_joined'] && $row['has_no_spot'],
                hasNoSpot: $row['has_no_spot'],
                team: $row['registers_whole_teams'] ? $teams[$row['entry_id'] !== null ? strtolower($row['team_id'] ?? '') : $round . '|' . $personId] ?? null : null,
                hasTeamWaiting: $row['entry_id'] !== null && isset($teams[$round . '|' . $personId]),
            );
        }

        $people = [];

        foreach ($rounds as $personId => $theirs) {
            $people[$personId] = new PersonsRounds($theirs, ($paid[$personId] ?? null)->ahead ?? []);
        }

        return $people;
    }

    /**
     * @param string $person which people of the event - the condition of read()
     * @param array<string, string> $parameters
     *
     * @return array<string, non-empty-list<RoundPayment>> participant id => everything they paid, the first payment first
     */
    private function payments(string $person, array $parameters): array
    {
        /** @var list<array{id: string, participant_id: string, round_id: null|string, paid_at: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT paid.id, paid.participant_id, paid.round_id, paid.paid_at
FROM competition_round_registration paid
INNER JOIN competition_participant cp ON cp.id = paid.participant_id
WHERE cp.competition_id = :competitionId
    {$person}
    AND cp.deleted_at IS NULL
    AND paid.paid_at IS NOT NULL
ORDER BY paid.paid_at, paid.id
SQL,
            $parameters,
        );
        $payments = [];

        foreach ($rows as $row) {
            $payments[strtolower($row['participant_id'])][] = new RoundPayment(
                id: strtolower($row['id']),
                roundId: $row['round_id'] !== null ? strtolower($row['round_id']) : null,
                paidAt: new DateTimeImmutable($row['paid_at']),
            );
        }

        return $payments;
    }

    private static function date(null|string $value): null|DateTimeImmutable
    {
        return $value !== null ? new DateTimeImmutable($value) : null;
    }
}
