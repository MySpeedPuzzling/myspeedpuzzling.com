<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RegistrationAnswerState;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;

/**
 * How many people said what to one of the organiser's own questions - whoever orders shirts sees how many of each, and how many
 * are still missing. Numbers only, nobody by name.
 */
readonly final class RegistrationQuestionCounts
{
    private function __construct(
        public int $people,
        public int $answered,
        // "I don't know yet" is a line of its own: nobody forgot
        public int $notKnownYet,
        // No answer is not "No"
        public int $notAnswered,
        // Of the question about the pair or team: whoever is in one by now is not waited for, whatever they answered
        public int $inTeam,
        /** @var array<string, int> option id, `yes` or `no` => people; every one that is offered, those put aside with somebody only */
        public array $byOption,
        // Of a number
        public int $sum,
        public int $aboveTheLimit,
    ) {
    }

    /**
     * @param list<RegistrationOwnAnswer> $answers of everybody it is about, an empty one too, without those in a pair or team
     * @param bool $waitsForAnswers else a missing answer says nothing: it may be deleted by now
     */
    public static function of(RegistrationQuestion $question, array $answers, bool $waitsForAnswers, int $inTeam = 0): self
    {
        $states = array_count_values(array_map(static fn (RegistrationOwnAnswer $answer): string => RegistrationAnswerState::of($answer)->value, $answers));
        $isNumber = $question->kind === RegistrationQuestionKind::Number;

        return new self(
            people: count($answers) + $inTeam,
            answered: $states[RegistrationAnswerState::Answered->value] ?? 0,
            notKnownYet: $states[RegistrationAnswerState::NotKnownYet->value] ?? 0,
            notAnswered: $waitsForAnswers ? $states[RegistrationAnswerState::NotAnswered->value] ?? 0 : 0,
            inTeam: $inTeam,
            byOption: self::byOption($question, $answers),
            sum: $isNumber ? array_sum(array_map(static fn (RegistrationOwnAnswer $answer): int => (int) $answer->text, $answers)) : 0,
            aboveTheLimit: count(array_filter($answers, $question->isAboveTheLimit(...))),
        );
    }

    /**
     * @param list<RegistrationOwnAnswer> $answers
     *
     * @return array<string, int>
     */
    private static function byOption(RegistrationQuestion $question, array $answers): array
    {
        $isYesNo = $question->kind === RegistrationQuestionKind::YesNo;

        if ($isYesNo === false && $question->kind->hasOptions() === false) {
            return [];
        }

        $chosen = array_count_values(array_merge(...array_map(
            static fn (RegistrationOwnAnswer $answer): array => $isYesNo ? array_filter([$answer->text], static fn (string $text): bool => $text !== '') : $answer->optionIds,
            $answers,
        )));

        if ($isYesNo) {
            return ['yes' => $chosen['yes'] ?? 0, 'no' => $chosen['no'] ?? 0];
        }

        $people = [];

        foreach ($question->options as $option) {
            $count = $chosen[$option->id] ?? 0;

            if ($option->isAside === false || $count > 0) {
                $people[$option->id] = $count;
            }
        }

        return $people;
    }
}
