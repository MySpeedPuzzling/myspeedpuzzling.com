<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\RegistrationPhoneQuestion;

/**
 * The phone numbers people gave when they registered (docs/features/competitions-management/registration.md "Phone number"):
 * personal data only the person and the event's organisers see. Nothing else may read them - RegistrationPhoneCoverageTest
 * names every place that does.
 */
readonly final class GetRegistrationPhones
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /** RegistrationQuestions::asksForPhone() of a competition row */
    public static function sqlAsked(string $competition): string
    {
        $off = RegistrationPhoneQuestion::Off->value;

        return "{$competition}.registration_phone_question <> '{$off}' AND ({$competition}.date_from IS NOT NULL OR {$competition}.date_to IS NOT NULL)";
    }

    /** The player's own number at the event, by their live row */
    public function ofPlayer(string $competitionId, string $playerId): null|string
    {
        $phone = $this->database->fetchOne(
            <<<SQL
SELECT cp.phone
FROM competition_participant cp
WHERE cp.competition_id = :competitionId
    AND cp.player_id = :playerId
    AND cp.deleted_at IS NULL
    AND cp.phone IS NOT NULL
ORDER BY cp.id
LIMIT 1
SQL,
            ['competitionId' => $competitionId, 'playerId' => $playerId],
        );

        return is_string($phone) ? $phone : null;
    }

    /**
     * For the organisers' export
     *
     * @return array<string, string> participant id => number
     */
    public function ofCompetition(string $competitionId): array
    {
        /** @var array<string, string> $phones */
        $phones = $this->database->fetchAllKeyValue(
            <<<SQL
SELECT cp.id, cp.phone
FROM competition_participant cp
WHERE cp.competition_id = :competitionId
    AND cp.deleted_at IS NULL
    AND cp.phone IS NOT NULL
SQL,
            ['competitionId' => $competitionId],
        );

        return $phones;
    }

    /** The export has the column: the event asks, or somebody has a number from before */
    public function areShownAt(string $competitionId): bool
    {
        $asked = self::sqlAsked('c');

        return $this->database->fetchOne(
            <<<SQL
SELECT ({$asked}) OR EXISTS (SELECT 1 FROM competition_participant cp WHERE cp.competition_id = c.id AND cp.phone IS NOT NULL)
FROM competition c
WHERE c.id = :competitionId
SQL,
            ['competitionId' => $competitionId],
        ) === true;
    }

    /**
     * Numbers, and answers to the organiser's own questions, at an event that lost its date, by the rule of GetGuestRegistrationsWithoutEventDate - of everybody, with an
     * account too. A row without the moment of its registration counts from its connection, else from its own beginning.
     *
     * @return list<string> participant ids
     */
    public function toForgetWithoutEventDate(int $days): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            <<<SQL
SELECT cp.id
FROM competition_participant cp
INNER JOIN competition c ON c.id = cp.competition_id
LEFT JOIN LATERAL (
    SELECT MAX(cr.starts_at + CASE WHEN cr.day_known THEN INTERVAL '0 days' ELSE INTERVAL '6 days' END) AS last_day
    FROM competition_round cr
    WHERE cr.competition_id = c.id
) rounds ON TRUE
WHERE (
        cp.phone IS NOT NULL
        OR cp.answers_reminded_at IS NOT NULL
        OR cp.answer_reminders_refused_at IS NOT NULL
        OR (c.registration_has_own_questions AND EXISTS (SELECT 1 FROM competition_registration_answer answer WHERE answer.participant_id = cp.id))
        OR (c.registration_has_own_questions AND EXISTS (SELECT 1 FROM competition_registration_change changed WHERE changed.participant_id = cp.id))
        OR EXISTS (SELECT 1 FROM competition_team_wish wish WHERE wish.asked_by_id = cp.id)
        OR EXISTS (SELECT 1 FROM competition_team_registration waiting_team WHERE waiting_team.captain_id = cp.id AND waiting_team.team_id IS NULL)
        OR EXISTS (SELECT 1 FROM competition_team_place place WHERE place.participant_id = cp.id)
        OR EXISTS (SELECT 1 FROM competition_registration_name_declined declined WHERE declined.competition_id = c.id AND declined.named_by_id = cp.player_id)
        OR EXISTS (SELECT 1 FROM notification told WHERE told.target_competition_participant_id = cp.id AND told.type = :named)
    )
    AND c.date_from IS NULL
    AND c.date_to IS NULL
    AND COALESCE(cp.registered_at, cp.connected_at, uuid_extract_timestamp(cp.id) AT TIME ZONE 'UTC', '-infinity') < CAST(:now AS timestamp) - CAST(:months AS integer) * INTERVAL '1 month'
    AND (rounds.last_day IS NULL OR rounds.last_day < CAST(:now AS timestamp) - CAST(:days AS integer) * INTERVAL '1 day')
ORDER BY cp.id
SQL,
            ['now' => $this->clock->now()->format('Y-m-d H:i:s'), 'days' => $days + 1, 'named' => NotificationType::NamedAsTeammate->value, 'months' => GetGuestRegistrationsWithoutEventDate::KEEP_MONTHS],
        );

        return $ids;
    }
}
