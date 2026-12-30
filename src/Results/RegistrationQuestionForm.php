<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RegistrationQuestionRefusal;

/**
 * "Questions from the organisers" of a form (templates/_registration_questions.html.twig)
 */
readonly final class RegistrationQuestionForm
{
    public function __construct(
        /** @var list<RegistrationQuestionField> */
        public array $fields,
    ) {
    }

    /**
     * Of a registration, or of rounds being added
     *
     * @param array<string, string> $errors field => translation key, of the whole form
     * @param list<string> $listedRoundIds the rounds that can be ticked, where people choose them
     * @param list<string> $tickedRoundIds
     *
     * @return null|self null = nothing is asked, whatever they tick
     */
    public static function ofRegistration(null|PersonsRegistrationQuestions $questions, RegistrationOwnAnswers $typed, array $errors = [], array $listedRoundIds = [], array $tickedRoundIds = [], bool $choosesRounds = false): null|self
    {
        $asked = $questions?->askedWith($listedRoundIds) ?? [];

        return $asked === [] ? null : new self(array_values(array_map(
            static fn (RegistrationQuestionAsked $one): RegistrationQuestionField => new RegistrationQuestionField(
                $one,
                $typed->to($one->question->id),
                isNeeded: $one->question->hasToBeAnswered($choosesRounds),
                error: $errors[RegistrationQuestionRefusal::fieldOf($one->question->id)] ?? null,
                isHidden: $one->question->isAbout($tickedRoundIds, $choosesRounds) === false,
                offersNotKnownYet: $one->question->offersNotKnownYet($choosesRounds),
            ),
            $asked,
        )));
    }

    /**
     * Of "Your registration"
     *
     * @param array<string, RegistrationQuestionAsked> $asked
     * @param null|RegistrationOwnAnswers $typed what was sent and refused
     * @param null|RegistrationOwnAnswers $shown what the page had shown them before that
     * @param array<string, string> $errors
     */
    public static function ofAnswers(PersonsRegistrationQuestions $questions, array $asked, bool $choosesRounds, null|RegistrationOwnAnswers $typed = null, null|RegistrationOwnAnswers $shown = null, array $errors = []): self
    {
        return new self(array_values(array_map(
            static function (RegistrationQuestionAsked $one) use ($questions, $choosesRounds, $typed, $shown, $errors): RegistrationQuestionField {
                $kept = $questions->answers->to($one->question->id);
                $team = $questions->teamOf($one);
                // Of a team only the name can change, and only as long as it is open: else the page has nothing to send
                $asIs = $team !== null ? new RegistrationOwnAnswer($team->isNameOpen && $one->question->asksTeamName ? $team->nameToChange : '') : $kept;

                return new RegistrationQuestionField(
                    $one,
                    $typed?->to($one->question->id) ?? $asIs,
                    isNeeded: $team === null && $one->question->hasToBeAnswered($choosesRounds),
                    error: $errors[RegistrationQuestionRefusal::fieldOf($one->question->id)] ?? null,
                    // Somebody else in the team may have changed its name since: a second save is about the name as it is now
                    shown: $team !== null ? $asIs : $shown?->to($one->question->id) ?? $asIs,
                    kept: $kept,
                    offersNotKnownYet: $team === null && $one->question->offersNotKnownYet($choosesRounds),
                    team: $team,
                );
            },
            $asked,
        )));
    }

    public function isHidden(): bool
    {
        return array_all($this->fields, static fn (RegistrationQuestionField $field): bool => $field->isHidden);
    }

    /** Some have to be answered and some not: only then the star is explained */
    public function isMixed(): bool
    {
        $needed = count(array_filter($this->fields, static fn (RegistrationQuestionField $field): bool => $field->isNeeded));

        return $needed > 0 && $needed < count($this->fields);
    }

    public function asksForPeople(): bool
    {
        return array_any($this->fields, static fn (RegistrationQuestionField $field): bool => $field->asked->question->kind === RegistrationQuestionKind::People || $field->asked->question->asksPeople);
    }

    /**
     * @return array<string, array<string, string>> field => what the words of its mistake need
     */
    public function errorParameters(): array
    {
        return array_combine(
            array_map(static fn (RegistrationQuestionField $field): string => $field->id(), $this->fields),
            array_map(static fn (RegistrationQuestionField $field): array => $field->errorParameters(), $this->fields),
        );
    }

    /**
     * @return array<string, string> field => the id its mistake is linked to
     */
    public function anchors(): array
    {
        $ids = array_map(static fn (RegistrationQuestionField $field): string => $field->id(), $this->fields);

        return array_combine($ids, $ids);
    }
}
