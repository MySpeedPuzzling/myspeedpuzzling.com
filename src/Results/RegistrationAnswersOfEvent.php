<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetAnswer;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetQuestion;
use SpeedPuzzling\Web\Value\RegistrationAnswerState;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\SheetAnswerValue;

/**
 * The organiser's own registration questions with everybody's answers - for the event's organisers only
 * (RegistrationAnswersForOrganisers).
 */
readonly final class RegistrationAnswersOfEvent
{
    public function __construct(
        /** @var list<ParticipantsSheetQuestion> in the organiser's order, those put aside too */
        public array $questions,
        /** @var array<string, RegistrationQuestionAsked> by id */
        private array $asked,
        /** @var array<string, RegistrationOwnAnswers> participant id => theirs */
        private array $answers,
        public bool $choosesRounds,
        // Somebody can still answer: else a missing answer says nothing (it may be deleted by now)
        private bool $waitsForAnswers,
        private string $yes,
        private string $no,
    ) {
    }

    /**
     * What a person was asked and says. A question that is not about them is not in it, as on their own page.
     *
     * @param list<string> $roundIds their places and waits, where people choose their rounds
     *
     * @return array<string, ParticipantsSheetAnswer> question id => the answer
     */
    public function of(string $participantId, array $roundIds): array
    {
        $answers = $this->answers[$participantId] ?? new RegistrationOwnAnswers();
        $shown = [];

        foreach ($this->theirs($answers, $roundIds) as $id => $asked) {
            $answer = $answers->to($id);
            $state = RegistrationAnswerState::of($answer);

            if ($state === RegistrationAnswerState::NotAnswered && ($asked->question->isAside || $this->waitsForAnswers === false)) {
                continue;
            }

            $shown[$id] = new ParticipantsSheetAnswer($state, $state === RegistrationAnswerState::Answered ? $this->text($asked, $answer) : '', SheetAnswerValue::of($answer));
        }

        return $shown;
    }

    public function question(string $id): null|RegistrationQuestion
    {
        return ($this->asked[$id] ?? null)?->question;
    }

    public function answerOf(string $participantId, string $questionId): RegistrationOwnAnswer
    {
        return ($this->answers[$participantId] ?? new RegistrationOwnAnswers())->to($questionId);
    }

    /**
     * Whether the organiser may correct what somebody says to it: while the answers are kept, and only where the person is asked
     *
     * @param list<string> $roundIds as for of()
     */
    public function canBeCorrected(string $participantId, array $roundIds, string $questionId): bool
    {
        return array_any($this->questions, static fn (ParticipantsSheetQuestion $one): bool => $one->id === $questionId && $one->edit !== null)
            && isset($this->theirs($this->answers[$participantId] ?? new RegistrationOwnAnswers(), $roundIds)[$questionId]);
    }

    /**
     * @param list<string> $roundIds
     *
     * @return array<string, RegistrationQuestionAsked>
     */
    private function theirs(RegistrationOwnAnswers $answers, array $roundIds): array
    {
        return new PersonsRegistrationQuestions($this->asked, $this->choosesRounds, $answers, $roundIds, isFirstTime: $this->choosesRounds && $roundIds === [])->theirsWithThosePutAside();
    }

    private function text(RegistrationQuestionAsked $asked, RegistrationOwnAnswer $answer): string
    {
        $question = $asked->question;

        if ($question->kind->hasOptions()) {
            $chosen = [];

            foreach ($question->options as $option) {
                if (in_array($option->id, $answer->optionIds, true)) {
                    $chosen[] = $option->label;
                }
            }

            return implode(', ', $chosen);
        }

        if ($question->kind === RegistrationQuestionKind::YesNo) {
            return $answer->text === 'yes' ? $this->yes : $this->no;
        }

        // The name of the pair or team before the people in it
        return implode(' · ', array_filter([$answer->text, implode(', ', $answer->people)], static fn (string $part): bool => $part !== ''));
    }
}
