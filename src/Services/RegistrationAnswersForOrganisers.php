<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\MessageHandler\EraseParticipantEmailsHandler;
use SpeedPuzzling\Web\Query\GetRegistrationQuestions;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetQuestion;
use SpeedPuzzling\Web\Results\PersonsRounds;
use SpeedPuzzling\Web\Results\RegistrantInRounds;
use SpeedPuzzling\Web\Results\RegistrationAnswersOfEvent;
use SpeedPuzzling\Web\Results\RegistrationQuestionAsked;
use SpeedPuzzling\Web\Results\RegistrationQuestionNumbers;
use SpeedPuzzling\Web\Value\RegistrationAvailability;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RegistrationQuestionOption;
use SpeedPuzzling\Web\Value\RegistrationStatus;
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
        private GetRoundRegistrations $getRoundRegistrations,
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
        $choosesRounds = $event !== false && $event['registration_managed'] && $event['registration_by_round'];
        // Somebody can still answer, so an answer can still be corrected
        $waitsForAnswers = $event !== false && $event['registration_managed'] && $this->areAnswersKept($event);
        $yes = $this->translator->trans('registration_question.yes');
        $no = $this->translator->trans('registration_question.no');

        return new RegistrationAnswersOfEvent(
            questions: array_values(array_map(
                fn (RegistrationQuestionAsked $one): ParticipantsSheetQuestion => new ParticipantsSheetQuestion(
                    $one->question->id,
                    $this->labels->forOrganisers($one),
                    $one->question->isAside,
                    $waitsForAnswers && $one->question->isAside === false ? self::edit($one->question->kind) : null,
                    self::maxLength($one->question->kind),
                    $one->question->kind === RegistrationQuestionKind::YesNo
                        ? [new RegistrationQuestionOption('yes', $yes), new RegistrationQuestionOption('no', $no)]
                        : $one->question->options,
                    $one->question->offersNotKnownYet($choosesRounds),
                    $waitsForAnswers && $one->question->isAside === false && in_array($one->question->kind, [RegistrationQuestionKind::People, RegistrationQuestionKind::PairOrTeam], true),
                    $one->question->maxNumber,
                ),
                $asked,
            )),
            asked: $asked,
            answers: $asked !== [] ? $this->getRegistrationQuestions->answersAt($competitionId, $participantId) : [],
            choosesRounds: $choosesRounds,
            waitsForAnswers: $waitsForAnswers,
            yes: $yes,
            no: $no,
        );
    }

    /** Whom somebody names is theirs to say, and the pairs and teams are made in the rounds */
    private static function edit(RegistrationQuestionKind $kind): null|string
    {
        return match ($kind) {
            RegistrationQuestionKind::ShortText => ParticipantsSheetQuestion::EDIT_TEXT,
            RegistrationQuestionKind::LongText => ParticipantsSheetQuestion::EDIT_LINES,
            RegistrationQuestionKind::Number => ParticipantsSheetQuestion::EDIT_NUMBER,
            RegistrationQuestionKind::OneOfList, RegistrationQuestionKind::YesNo => ParticipantsSheetQuestion::EDIT_ONE,
            RegistrationQuestionKind::SeveralOfList => ParticipantsSheetQuestion::EDIT_SEVERAL,
            RegistrationQuestionKind::People, RegistrationQuestionKind::PairOrTeam => null,
        };
    }

    private static function maxLength(RegistrationQuestionKind $kind): null|int
    {
        return match ($kind) {
            RegistrationQuestionKind::ShortText => RegistrationQuestion::SHORT_TEXT_MAX_LENGTH,
            RegistrationQuestionKind::LongText => RegistrationQuestion::LONG_TEXT_MAX_LENGTH,
            RegistrationQuestionKind::Number => RegistrationQuestion::NUMBER_MAX_DIGITS,
            default => null,
        };
    }

    /**
     * How many people say what, for the counts under each question in the registration settings: nobody who cancelled, the people
     * on the waitlist apart. Only at an event with questions - two statements more than atEvent(), three where people choose
     * their rounds.
     *
     * @return array<string, RegistrationQuestionNumbers> question id => the numbers, those put aside left out
     */
    public function numbersAt(string $competitionId): array
    {
        $answers = $this->atEvent($competitionId);
        /** @var array<string, null|string> $statuses */
        $statuses = $this->database->fetchAllKeyValue(
            'SELECT id, registration_status FROM competition_participant WHERE competition_id = :competitionId AND deleted_at IS NULL',
            ['competitionId' => $competitionId],
        );
        $rounds = $answers->choosesRounds ? $this->getRoundRegistrations->ofCompetition($competitionId) : null;

        return $answers->count(array_map(
            static fn (string $id, null|string $status): RegistrantInRounds => new RegistrantInRounds(
                $id,
                $status === RegistrationStatus::Waitlisted->value,
                $rounds !== null ? $rounds[$id] ?? new PersonsRounds() : null,
            ),
            array_keys($statuses),
            $statuses,
        ));
    }

    /**
     * How many people answered each question, "I don't know yet" is none
     *
     * @return array<string, int> question id => people, those with an answer only
     */
    public function countAnswered(string $competitionId): array
    {
        /** @var array<string, int> $counts */
        $counts = $this->database->fetchAllKeyValue(
            <<<SQL
SELECT a.question_id, COUNT(*)
FROM competition_registration_answer a
INNER JOIN competition_registration_question q ON q.id = a.question_id
INNER JOIN competition_participant p ON p.id = a.participant_id
WHERE q.competition_id = :competitionId
    AND p.deleted_at IS NULL
    AND (a.text IS NOT NULL OR a.option_ids::text <> '[]' OR EXISTS (SELECT 1 FROM competition_registration_named_puzzler np WHERE np.answer_id = a.id))
GROUP BY a.question_id
SQL,
            ['competitionId' => $competitionId],
        );

        return $counts;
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
