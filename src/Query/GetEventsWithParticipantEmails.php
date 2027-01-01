<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\NotificationType;

/**
 * The events whose participants still have an organiser's e-mail address or a phone number and whose last day may have
 * ended more than `$days` days ago (participant-linking.md D15) - a rough cut in SQL (a day of margin for every zone),
 * the exact one in the event's zone is EraseParticipantEmailsHandler's. Events without dates keep the addresses
 * (nothing to count from) - except those of registrations without an account (GetGuestRegistrationsWithoutEventDate) and
 * phone numbers (GetRegistrationPhones::toForgetWithoutEventDate()).
 */
readonly final class GetEventsWithParticipantEmails
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<array{id: string, dateFrom: null|DateTimeImmutable, dateTo: null|DateTimeImmutable, registrationTimezone: null|string, countryCode: null|string, seriesCountryCode: null|string}>
     */
    public function endedBefore(int $days): array
    {
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT c.id, c.date_from, c.date_to, c.registration_timezone, c.location_country_code, cs.location_country_code AS series_country_code
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE COALESCE(c.date_to, c.date_from) IS NOT NULL
    AND CAST(COALESCE(c.date_to, c.date_from) AS date) < CAST(CAST(:now AS timestamp) AS date) - CAST(:days AS integer)
    AND (
        EXISTS (SELECT 1 FROM competition_participant cp WHERE cp.competition_id = c.id AND (cp.email IS NOT NULL OR cp.phone IS NOT NULL OR cp.answers_reminded_at IS NOT NULL OR cp.answer_reminders_refused_at IS NOT NULL))
        OR EXISTS (SELECT 1 FROM guest_registration gr WHERE gr.competition_id = c.id)
        OR (c.registration_has_own_questions AND EXISTS (
            SELECT 1
            FROM competition_registration_question question
            INNER JOIN competition_registration_answer answer ON answer.question_id = question.id
            WHERE question.competition_id = c.id
        ))
        OR (c.registration_has_own_questions AND EXISTS (
            SELECT 1
            FROM competition_registration_question question
            INNER JOIN competition_registration_change changed ON changed.question_id = question.id
            WHERE question.competition_id = c.id
        ))
        OR EXISTS (SELECT 1 FROM competition_registration_look look WHERE look.competition_id = c.id)
        OR EXISTS (
            SELECT 1
            FROM competition_round round
            INNER JOIN competition_team team ON team.round_id = round.id
            INNER JOIN competition_team_wish wish ON wish.team_id = team.id
            WHERE round.competition_id = c.id
        )
        OR EXISTS (
            SELECT 1
            FROM competition_round round
            INNER JOIN competition_team_registration waiting_team ON waiting_team.round_id = round.id AND waiting_team.team_id IS NULL
            WHERE round.competition_id = c.id
        )
        OR EXISTS (
            SELECT 1
            FROM competition_round round
            INNER JOIN competition_team_registration placed_team ON placed_team.round_id = round.id
            INNER JOIN competition_team_place place ON place.registration_id = placed_team.id
            WHERE round.competition_id = c.id
        )
        OR EXISTS (SELECT 1 FROM competition_registration_name_declined declined WHERE declined.competition_id = c.id)
        OR c.id IN (
            SELECT told_of.competition_id
            FROM notification told
            INNER JOIN competition_participant told_of ON told_of.id = told.target_competition_participant_id
            WHERE told.target_competition_participant_id IS NOT NULL AND told.type = :named
        )
    )
ORDER BY c.id
SQL,
            ['now' => $this->clock->now()->format('Y-m-d H:i:s'), 'days' => $days - 1, 'named' => NotificationType::NamedAsTeammate->value],
        );

        $events = [];

        foreach ($rows as $row) {
            /** @var array{id: string, date_from: null|string, date_to: null|string, registration_timezone: null|string, location_country_code: null|string, series_country_code: null|string} $row */
            $events[] = [
                'id' => $row['id'],
                'dateFrom' => $row['date_from'] !== null ? new DateTimeImmutable($row['date_from']) : null,
                'dateTo' => $row['date_to'] !== null ? new DateTimeImmutable($row['date_to']) : null,
                'registrationTimezone' => $row['registration_timezone'],
                'countryCode' => $row['location_country_code'],
                'seriesCountryCode' => $row['series_country_code'],
            ];
        }

        return $events;
    }
}
