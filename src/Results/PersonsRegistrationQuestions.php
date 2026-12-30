<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;

/**
 * The organiser's own questions of an event as one person meets them (docs/features/competitions-management/registration.md
 * "Own questions"), with what they answered. Whom a question is asked is decided by RegistrationQuestion::isAsked(), the same as
 * when the registration is written (RegistrationOwnQuestions).
 */
readonly final class PersonsRegistrationQuestions
{
    public function __construct(
        /** @var array<string, RegistrationQuestionAsked> by id, in the organiser's order, those put aside too */
        private array $questions,
        private bool $choosesRounds,
        public RegistrationOwnAnswers $answers = new RegistrationOwnAnswers(),
        /** @var list<string> their places and waits, where people choose their rounds */
        private array $roundIds = [],
        // Nothing of theirs at the event yet
        private bool $isFirstTime = true,
        /** @var array<string, PersonsTeam> round id => the pair or team they are in already */
        private array $teams = [],
    ) {
    }

    public function ofSomebodyNew(): self
    {
        return new self($this->questions, $this->choosesRounds);
    }

    /**
     * What registering asks them, or adding rounds
     *
     * @param list<string> $roundIds the rounds they may choose or chose
     *
     * @return array<string, RegistrationQuestionAsked>
     */
    public function askedWith(array $roundIds = []): array
    {
        return array_filter($this->questions, fn (RegistrationQuestionAsked $asked): bool => $asked->question->isAsked(
            $roundIds,
            $this->choosesRounds,
            $this->isFirstTime,
            $this->roundIds,
            isAnswered: $this->answers->to($asked->question->id)->isEmpty() === false,
        ));
    }

    /**
     * What is about them now - "Your registration", which RegistrationOwnQuestions::change() takes changes of. Nothing before they have
     * a round: the questions come with the first one.
     *
     * @return array<string, RegistrationQuestionAsked>
     */
    public function theirs(): array
    {
        return array_filter($this->theirsWithThosePutAside(), static fn (RegistrationQuestionAsked $asked): bool => $asked->question->isAside === false);
    }

    /**
     * For the organisers, who keep what was answered before a question was put aside
     *
     * @return array<string, RegistrationQuestionAsked>
     */
    public function theirsWithThosePutAside(): array
    {
        return $this->isFirstTime ? [] : array_filter(
            $this->questions,
            fn (RegistrationQuestionAsked $asked): bool => $asked->question->isAbout($this->roundIds, $this->choosesRounds),
        );
    }

    /** They answered something, "I don't know yet" too */
    public function saidSomething(): bool
    {
        return array_any($this->theirs(), fn (RegistrationQuestionAsked $asked): bool => $this->answers->to($asked->question->id)->isEmpty() === false);
    }

    /** The pair or team this question is about, once the organisers put it together */
    public function teamOf(RegistrationQuestionAsked $asked): null|PersonsTeam
    {
        return $asked->question->kind === RegistrationQuestionKind::PairOrTeam ? $this->teams[$asked->question->roundIds[0] ?? ''] ?? null : null;
    }

    /**
     * Whoever is in a pair or team has nothing left to say about it
     *
     * @return array<string, RegistrationQuestionAsked>
     */
    public function answered(): array
    {
        return array_filter($this->theirs(), fn (RegistrationQuestionAsked $asked): bool => $this->teamOf($asked) !== null || $this->answers->to($asked->question->id)->isOpen() === false);
    }

    /**
     * Not answered, or not known yet
     *
     * @return array<string, RegistrationQuestionAsked>
     */
    public function open(): array
    {
        return array_diff_key($this->theirs(), $this->answered());
    }
}
