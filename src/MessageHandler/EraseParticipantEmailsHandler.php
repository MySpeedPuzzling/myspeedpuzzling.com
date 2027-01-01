<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\EraseParticipantEmails;
use SpeedPuzzling\Web\Query\GetEventsWithParticipantEmails;
use SpeedPuzzling\Web\Query\GetGuestRegistrationsWithoutEventDate;
use SpeedPuzzling\Web\Query\GetRegistrationPhones;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\RegistrationAvailability;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The organisers' addresses of participants are kept for the claim invitations only (docs/features/
 * competitions-management/participant-linking.md D15): erased once 60 days have passed since the end of the event's last
 * day in the event's zone (the zone of its registration, else of its or its series' country - Competition::endsAt()).
 * The registrations without an account go with them (registration.md "Deleting") - also at an event that lost its date
 * (GetGuestRegistrationsWithoutEventDate). So do the phone numbers given at a registration and when somebody was asked for missing
 * answers, with an account too; an
 * address the organiser wrote there has nothing to count from and stays.
 */
#[AsMessageHandler]
readonly final class EraseParticipantEmailsHandler
{
    public const int KEEP_DAYS = 60;

    public function __construct(
        private GetEventsWithParticipantEmails $getEventsWithParticipantEmails,
        private GetGuestRegistrationsWithoutEventDate $getGuestRegistrationsWithoutEventDate,
        private GetRegistrationPhones $getRegistrationPhones,
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(EraseParticipantEmails $message): int
    {
        $now = $this->clock->now();
        $ended = [];

        foreach ($this->getEventsWithParticipantEmails->endedBefore(self::KEEP_DAYS) as $event) {
            $zone = RoundTimezone::resolve($event['registrationTimezone'], $event['countryCode'], $event['seriesCountryCode']);
            $endsAt = RegistrationAvailability::eventEndsAt($event['dateFrom'], $event['dateTo'], $zone);

            if ($endsAt !== null && $endsAt->modify(sprintf('+%d days', self::KEEP_DAYS)) <= $now) {
                $ended[] = $event['id'];
            }
        }

        $erased = $this->eraseGuestsWithoutEventDate() + $this->eraseAnswersWithoutEventDate();

        if ($ended === []) {
            return $erased;
        }

        // The address and its personal link - the participant stays with the event's results. In bulk for the reason below.
        $this->database->executeStatement(
            'DELETE FROM guest_registration WHERE competition_id IN (:ids)',
            ['ids' => $ended],
            ['ids' => ArrayParameterType::STRING],
        );

        // What people answered to the organiser's own questions, names of others too (foreign key) - also of people removed
        $erased += (int) $this->database->executeStatement(
            'DELETE FROM competition_registration_answer WHERE participant_id IN (SELECT id FROM competition_participant WHERE competition_id IN (:ids))',
            ['ids' => $ended],
            ['ids' => ArrayParameterType::STRING],
        );

        // ... that they changed them, and which organiser looked when
        $erased += (int) $this->database->executeStatement(
            'DELETE FROM competition_registration_change WHERE participant_id IN (SELECT id FROM competition_participant WHERE competition_id IN (:ids))',
            ['ids' => $ended],
            ['ids' => ArrayParameterType::STRING],
        );
        $erased += (int) $this->database->executeStatement(
            'DELETE FROM competition_registration_look WHERE competition_id IN (:ids)',
            ['ids' => $ended],
            ['ids' => ArrayParameterType::STRING],
        );

        // ... whom they asked for on a place of their pair or team
        $erased += (int) $this->database->executeStatement(
            'DELETE FROM competition_team_wish WHERE asked_by_id IN (SELECT id FROM competition_participant WHERE competition_id IN (:ids))',
            ['ids' => $ended],
            ['ids' => ArrayParameterType::STRING],
        );

        // ... whom somebody wrote down of a pair or team that never got its places (registration.md "One person registers ...")
        $erased += (int) $this->database->executeStatement(
            'DELETE FROM competition_team_registration WHERE team_id IS NULL AND round_id IN (SELECT id FROM competition_round WHERE competition_id IN (:ids))',
            ['ids' => $ended],
            ['ids' => ArrayParameterType::STRING],
        );

        // ... whose place in a pair or team was written down by its captain, and which account was picked with the name
        $erased += (int) $this->database->executeStatement(
            'DELETE FROM competition_team_place WHERE participant_id IN (SELECT id FROM competition_participant WHERE competition_id IN (:ids))',
            ['ids' => $ended],
            ['ids' => ArrayParameterType::STRING],
        );

        // ... and who was told of it, or said "This is not me"
        $erased += (int) $this->database->executeStatement(
            'DELETE FROM competition_registration_name_declined WHERE competition_id IN (:ids)',
            ['ids' => $ended],
            ['ids' => ArrayParameterType::STRING],
        );
        $erased += (int) $this->database->executeStatement(
            'DELETE FROM notification WHERE type = :type AND target_competition_participant_id IN (SELECT id FROM competition_participant WHERE competition_id IN (:ids))',
            ['ids' => $ended, 'type' => NotificationType::NamedAsTeammate->value],
            ['ids' => ArrayParameterType::STRING],
        );

        // A genuine bulk operation (CLAUDE.md exception): every address and number of every participant of the
        // ended events, rows not loaded one by one. Only columns nothing but the organisers' tools and the person's own page
        // read, so no participants lock - like account deletion, it spans many events in one statement.
        return $erased + (int) $this->database->executeStatement(
            <<<SQL
UPDATE competition_participant
SET email = NULL, phone = NULL, answers_reminded_at = NULL, answer_reminders = 0, answer_reminders_refused_at = NULL
WHERE competition_id IN (:ids)
    AND (email IS NOT NULL OR phone IS NOT NULL OR answers_reminded_at IS NOT NULL OR answer_reminders_refused_at IS NOT NULL)
SQL,
            ['ids' => $ended],
            ['ids' => ArrayParameterType::STRING],
        );
    }

    /** In bulk like the rest: many events in one statement, no participants lock */
    private function eraseGuestsWithoutEventDate(): int
    {
        $registrations = $this->getGuestRegistrationsWithoutEventDate->toForget(self::KEEP_DAYS);

        if ($registrations === []) {
            return 0;
        }

        $erased = $this->database->executeStatement(
            'UPDATE competition_participant SET email = NULL WHERE id IN (SELECT participant_id FROM guest_registration WHERE id IN (:ids)) AND email IS NOT NULL',
            ['ids' => $registrations],
            ['ids' => ArrayParameterType::STRING],
        );
        $this->database->executeStatement(
            'DELETE FROM guest_registration WHERE id IN (:ids)',
            ['ids' => $registrations],
            ['ids' => ArrayParameterType::STRING],
        );

        return (int) $erased;
    }

    /** Phone numbers and the answers to the organiser's own questions */
    private function eraseAnswersWithoutEventDate(): int
    {
        // When an organiser last looked for changed answers: nothing to count from but the look itself
        $answers = (int) $this->database->executeStatement(
            'DELETE FROM competition_registration_look look USING competition c WHERE c.id = look.competition_id AND c.date_from IS NULL AND c.date_to IS NULL AND look.looked_at < :before',
            ['before' => $this->clock->now()->modify(sprintf('-%d months', GetGuestRegistrationsWithoutEventDate::KEEP_MONTHS))->format('Y-m-d H:i:s')],
        );
        $participants = $this->getRegistrationPhones->toForgetWithoutEventDate(self::KEEP_DAYS);

        if ($participants === []) {
            return $answers;
        }

        $answers += (int) $this->database->executeStatement(
            'DELETE FROM competition_registration_answer WHERE participant_id IN (:ids)',
            ['ids' => $participants],
            ['ids' => ArrayParameterType::STRING],
        );

        $answers += (int) $this->database->executeStatement(
            'DELETE FROM competition_registration_change WHERE participant_id IN (:ids)',
            ['ids' => $participants],
            ['ids' => ArrayParameterType::STRING],
        );
        $answers += (int) $this->database->executeStatement(
            'DELETE FROM competition_team_wish WHERE asked_by_id IN (:ids)',
            ['ids' => $participants],
            ['ids' => ArrayParameterType::STRING],
        );
        $answers += (int) $this->database->executeStatement(
            'DELETE FROM competition_team_registration WHERE team_id IS NULL AND captain_id IN (:ids)',
            ['ids' => $participants],
            ['ids' => ArrayParameterType::STRING],
        );
        $answers += (int) $this->database->executeStatement(
            'DELETE FROM competition_team_place WHERE participant_id IN (:ids)',
            ['ids' => $participants],
            ['ids' => ArrayParameterType::STRING],
        );
        $answers += (int) $this->database->executeStatement(
            'DELETE FROM competition_registration_name_declined WHERE (competition_id, named_by_id) IN (SELECT competition_id, player_id FROM competition_participant WHERE id IN (:ids))',
            ['ids' => $participants],
            ['ids' => ArrayParameterType::STRING],
        );
        $answers += (int) $this->database->executeStatement(
            'DELETE FROM notification WHERE type = :type AND target_competition_participant_id IN (:ids)',
            ['ids' => $participants, 'type' => NotificationType::NamedAsTeammate->value],
            ['ids' => ArrayParameterType::STRING],
        );

        return $answers + (int) $this->database->executeStatement(
            <<<SQL
UPDATE competition_participant
SET phone = NULL, answers_reminded_at = NULL, answer_reminders = 0, answer_reminders_refused_at = NULL
WHERE id IN (:ids)
    AND (phone IS NOT NULL OR answers_reminded_at IS NOT NULL OR answer_reminders_refused_at IS NOT NULL)
SQL,
            ['ids' => $participants],
            ['ids' => ArrayParameterType::STRING],
        );
    }
}
