<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantsSheet;

use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetAnswerReminders;
use SpeedPuzzling\Web\Results\PersonWithMissingAnswers;
use SpeedPuzzling\Web\Results\RegistrationAnswersOfEvent;
use SpeedPuzzling\Web\Results\RegistrationQuestionAsked;
use SpeedPuzzling\Web\Services\AnswerReminderEmails;
use SpeedPuzzling\Web\Services\AnswerReminders;
use SpeedPuzzling\Web\Services\RegistrationQuestionLabels;
use SpeedPuzzling\Web\Value\AnswerReminderState;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * AnswerReminders for the participants sheet, in the organiser's language
 */
readonly final class SheetAnswerReminders
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private AnswerReminders $answerReminders,
        private AnswerReminderEmails $emails,
        private RegistrationQuestionLabels $labels,
        private TranslatorInterface $translator,
    ) {
    }

    /** Null = nobody can be asked now, and nobody was */
    public function atEvent(string $competitionId, RegistrationAnswersOfEvent $answers): null|ParticipantsSheetAnswerReminders
    {
        $competition = $this->competitionRepository->get($competitionId);
        $reminders = $this->answerReminders->atEvent($competition, $answers);

        if ($reminders === null || ($reminders->people === [] && $reminders->askedAt === [])) {
            return null;
        }

        $ask = $reminders->in(AnswerReminderState::Ask);
        $locale = $this->translator->getLocale();
        $labels = [];
        $languages = array_count_values(array_map(static fn (PersonWithMissingAnswers $person): string => $person->locale, array_values($ask)));
        arsort($languages);

        foreach ($ask as $person) {
            foreach ($person->questions as $asked) {
                $labels[$asked->question->id] ??= $this->labels->inAList($asked);
            }
        }

        return new ParticipantsSheetAnswerReminders(
            ask: array_map(static fn (PersonWithMissingAnswers $person): array => array_map(
                static fn (RegistrationQuestionAsked $asked): string => $asked->question->id,
                $person->questions,
            ), $ask),
            askedRecently: array_keys($reminders->in(AnswerReminderState::AskedRecently)),
            askYourself: array_keys($reminders->in(AnswerReminderState::AskYourself)),
            askedAt: $reminders->askedAt,
            labels: $labels,
            languages: $languages,
            lastDay: $this->emails->lastDay($competition, $locale),
            somebodyLeftSomeEmpty: $reminders->somebodyLeftSomeEmpty,
            email: $ask !== [] ? $this->emails->of(array_first($ask), $competition, $locale) : null,
        );
    }
}
