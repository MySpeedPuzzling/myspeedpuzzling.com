<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\MessageHandler\EraseParticipantEmailsHandler;
use SpeedPuzzling\Web\Query\GetRegistrationQuestions;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetQuestion;
use SpeedPuzzling\Web\Results\RegistrationAnswersOfEvent;
use SpeedPuzzling\Web\Results\RegistrationQuestionAsked;
use SpeedPuzzling\Web\Value\RegistrationAvailability;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What people answered to the organiser's own questions (docs/features/competitions-management/registration.md "Own
 * questions"), for the participants sheet and its export. Only behind COMPETITION_EDIT, and only at an event with questions
 * (Competition::$registrationHasOwnQuestions): three statements for any number of people.
 */
readonly final class RegistrationAnswersForOrganisers
{
    public function __construct(
        private Connection $database,
        private GetRegistrationQuestions $getRegistrationQuestions,
        private RegistrationQuestionLabels $labels,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
    ) {
    }

    public function atEvent(string $competitionId, null|string $participantId = null): RegistrationAnswersOfEvent
    {
        /** @var array{registration_managed: bool, registration_by_round: bool, date_from: null|string, date_to: null|string, registration_timezone: null|string, country_code: null|string, series_country_code: null|string}|false $event */
        $event = $this->database->fetchAssociative(
            <<<SQL
SELECT c.registration_managed, c.registration_by_round, c.date_from, c.date_to, c.registration_timezone,
    c.location_country_code AS country_code, cs.location_country_code AS series_country_code
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE c.id = :competitionId
SQL,
            ['competitionId' => $competitionId],
        );
        $asked = $event !== false ? $this->getRegistrationQuestions->ofCompetition($competitionId) : [];

        return new RegistrationAnswersOfEvent(
            questions: array_values(array_map(
                fn (RegistrationQuestionAsked $one): ParticipantsSheetQuestion => new ParticipantsSheetQuestion($one->question->id, $this->labels->of($one), $one->question->isAside),
                $asked,
            )),
            asked: $asked,
            answers: $asked !== [] ? $this->getRegistrationQuestions->answersAt($competitionId, $participantId) : [],
            choosesRounds: $event !== false && $event['registration_managed'] && $event['registration_by_round'],
            waitsForAnswers: $event !== false && $event['registration_managed'] && $this->areAnswersKept($event),
            yes: $this->translator->trans('registration_question.yes'),
            no: $this->translator->trans('registration_question.no'),
        );
    }

    /**
     * An event without a date asks nothing, and the answers go 60 days after its last one
     *
     * @param array{date_from: null|string, date_to: null|string, registration_timezone: null|string, country_code: null|string, series_country_code: null|string, ...} $event
     */
    private function areAnswersKept(array $event): bool
    {
        $endsAt = RegistrationAvailability::eventEndsAt(
            $event['date_from'] !== null ? new DateTimeImmutable($event['date_from']) : null,
            $event['date_to'] !== null ? new DateTimeImmutable($event['date_to']) : null,
            RoundTimezone::resolve($event['registration_timezone'], $event['country_code'], $event['series_country_code']),
        );

        return $endsAt !== null && $this->clock->now() < $endsAt->modify('+' . EraseParticipantEmailsHandler::KEEP_DAYS . ' days');
    }
}
