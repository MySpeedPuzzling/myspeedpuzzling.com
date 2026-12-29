<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;

/**
 * The answers on "Your registration" and on the personal link (docs/features/competitions-management/registration.md "Own
 * questions"): what is still open first, then what they answered; after the last day for changes the same as plain lines
 */
readonly final class OwnRegistrationAnswers
{
    private function __construct(
        public null|RegistrationQuestionForm $open,
        public null|RegistrationQuestionForm $answered,
        // Both, in the organiser's order
        public null|RegistrationQuestionForm $all,
        public bool $canChange,
        // The organiser's last day for changes, to be said as a day - null: until the event begins
        public null|DateTimeImmutable $lastDay,
    ) {
    }

    /**
     * @param array<string, string> $errors field => translation key
     *
     * @return null|self null = there is no question about them
     */
    public static function of(
        CompetitionEvent $event,
        EventRegistration $registration,
        null|RegistrationOwnAnswers $typed = null,
        null|RegistrationOwnAnswers $shown = null,
        array $errors = [],
        null|PersonsRegistrationQuestions $questions = null,
    ): null|self {
        $questions ??= $registration->ownQuestions;

        if ($questions === null || EventRegistration::hasOwnAnswersToShow($questions, $registration->answersCanChange) === false) {
            return null;
        }

        if ($registration->answersCanChange === false) {
            // Plain lines: only ever what is kept
            [$typed, $shown] = [null, null];
        }

        $form = static fn (array $asked): null|RegistrationQuestionForm => $asked === []
            ? null
            : RegistrationQuestionForm::ofAnswers($questions, $asked, $event->registrationByRound, $typed, $shown, $errors);
        $endsAt = $event->dateTo ?? $event->dateFrom;
        $lastDay = $event->registrationQuestions->answersUntil;

        return new self(
            open: $form($questions->open()),
            answered: $form($questions->answered()),
            all: $form($questions->theirs()),
            canChange: $registration->answersCanChange,
            lastDay: $lastDay !== null && $endsAt !== null && $lastDay->format('Y-m-d') > $endsAt->format('Y-m-d') ? $endsAt : $lastDay,
        );
    }

    /**
     * @return array<string, string> field => the id its mistake is linked to, in the page's order
     */
    public function anchors(): array
    {
        return [...$this->open?->anchors() ?? [], ...$this->answered?->anchors() ?? []];
    }
}
