<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\RoundRegistrant;
use SpeedPuzzling\Web\Services\OfficialResultsGuard;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RoundRegistrationState;

/**
 * Who holds a place in the rounds of an event and who waits for one (docs/features/competitions-management/
 * registration.md "Per round"), by RoundRegistrationState's rule. Removed people are not here. Names are the organiser's
 * record: `ofRound()` and `ofCompetition()` are for the organiser's pages only, `ofParticipant()` for the person themselves.
 */
readonly final class GetRoundRegistrations
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<RoundRegistrant> places by name first, then the waitlist in its order
     */
    public function ofRound(string $competitionId, string $roundId): array
    {
        return Uuid::isValid($roundId) ? $this->read($competitionId, roundId: strtolower($roundId)) : [];
    }

    /**
     * @return array<string, RoundRegistrant> round id => the person's place or wait there, by the rounds' start
     */
    public function ofParticipant(string $competitionId, string $participantId): array
    {
        $registrations = [];

        foreach ($this->read($competitionId, participantId: strtolower($participantId)) as $registrant) {
            $registrations[$registrant->roundId] = $registrant;
        }

        return $registrations;
    }

    /**
     * @return array<string, list<RoundRegistrant>> participant id => their places and waits
     */
    public function ofCompetition(string $competitionId): array
    {
        $people = [];

        foreach ($this->read($competitionId) as $registrant) {
            $people[$registrant->participantId][] = $registrant;
        }

        return $people;
    }

    /**
     * People who paid for some of their places only - with the choice switched off the event counts them as not paid
     * (RoundRegistrations::handBackToEvent())
     */
    public function countPartlyPaid(string $competitionId): int
    {
        return count(array_filter($this->ofCompetition($competitionId), static function (array $registrants): bool {
            $places = array_filter($registrants, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting() === false);
            $paid = array_filter($places, static fn (RoundRegistrant $registrant): bool => $registrant->isPaid());

            return $paid !== [] && count($paid) < count($places);
        }));
    }

    /**
     * @return list<RoundRegistrant>
     */
    private function read(string $competitionId, null|string $roundId = null, null|string $participantId = null): array
    {
        $going = CompetitionParticipantGoing::sql('cp');
        $isWaiting = RoundRegistrationState::sqlIsWaiting('crr', 'cp');
        $waitlisted = RegistrationStatus::Waitlisted->value;
        $holdsOfficialData = OfficialResultsGuard::sqlEntryHoldsOfficialData('cpr');
        $selfJoined = ParticipantSource::SelfJoined->value;
        $parameters = ['competitionId' => $competitionId];
        $person = '';
        $round = '';

        if ($roundId !== null) {
            $round = 'AND cr.id = :roundId';
            $parameters['roundId'] = $roundId;
        }

        // The place in the queue, counted over the whole round in one pass ...
        $position = 'ROW_NUMBER() OVER (PARTITION BY cr.id, cpr.id IS NULL ORDER BY crr.registered_at, crr.id)';

        // ... or for one person: who waits in their rounds before them - the other people of the event are not read
        if ($participantId !== null) {
            $isAhead = RoundRegistrationState::sqlIsWaiting('ahead', 'ahead_person');
            $position = <<<SQL
(
                SELECT COUNT(*) + 1
                FROM competition_round_registration ahead
                INNER JOIN competition_participant ahead_person ON ahead_person.id = ahead.participant_id
                WHERE ahead.round_id = cr.id AND {$isAhead} AND (ahead.registered_at, ahead.id) < (crr.registered_at, crr.id)
            )
SQL;
            $person = 'AND cp.id = :participantId';
            $parameters['participantId'] = $participantId;
        }

        /** @var list<array{participant_id: string, round_id: string, name: string, country: null|string, has_entry: bool, status: null|string, registered_at: null|string, paid_at: null|string, checked_in_at: null|string, waitlist_position: null|int, division: null|string, team_name: null|string, is_own_choice: bool, is_fixed: bool, is_only_waiting: bool}> $rows */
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
        cpr.id IS NOT NULL AS has_entry,
        crr.status,
        crr.registered_at,
        crr.paid_at,
        crr.checked_in_at,
        CASE WHEN cpr.id IS NULL THEN {$position} END AS waitlist_position,
        COALESCE(team_division.name, entry_division.name, asked_division.name) AS division,
        ct.name AS team_name,
        (cp.source = '{$selfJoined}' OR crr.registered_at IS NOT NULL) AS is_own_choice,
        COALESCE(cp.source = '{$selfJoined}' AND cp.registration_status = '{$waitlisted}', false) AS is_only_waiting,
        -- In a pair or team, with a recorded result or an online record: the organiser's to change
        (cpr.id IS NOT NULL AND (
            cpr.team_id IS NOT NULL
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
        {$round}
        {$person}
        AND ((cpr.id IS NOT NULL AND {$going}) OR (crr.status = '{$waitlisted}' AND {$isWaiting}))
) AS registrant
ORDER BY registrant.starts_at, registrant.round_name, registrant.round_id, registrant.waitlist_position NULLS FIRST, registrant.name, registrant.participant_id
SQL,
            $parameters,
        );

        $registrants = [];

        foreach ($rows as $row) {
            $status = RoundRegistrationState::of($row['has_entry'], RegistrationStatus::tryFrom((string) $row['status']));

            if ($status === null) {
                continue;
            }

            $registrants[] = new RoundRegistrant(
                participantId: strtolower($row['participant_id']),
                roundId: strtolower($row['round_id']),
                name: $row['name'],
                country: CountryCode::fromCode($row['country']),
                status: $status,
                registeredAt: self::date($row['registered_at']),
                paidAt: self::date($row['paid_at']),
                checkedInAt: self::date($row['checked_in_at']),
                waitlistPosition: $row['waitlist_position'],
                division: $row['division'],
                teamName: $row['team_name'],
                isOwnChoice: $row['is_own_choice'],
                isFixed: $row['is_fixed'],
                isOnlyWaiting: $row['is_only_waiting'],
            );
        }

        return $registrants;
    }

    private static function date(null|string $value): null|DateTimeImmutable
    {
        return $value !== null ? new DateTimeImmutable($value) : null;
    }
}
