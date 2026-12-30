<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RegistrationQuestionOption;
use SpeedPuzzling\Web\Value\RegistrationQuestionRefusal;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * One of the organiser's own questions as a field (templates/_registration_question.html.twig)
 */
readonly final class RegistrationQuestionField
{
    /** Words this short stand beside each other: sizes, letters, numbers */
    private const int SHORT_OPTION = 5;
    /** More answers than this are a list to open */
    private const int MOST_MARKS = 8;
    /** So many people have a line at once, more behind "Name more people" */
    private const int MOST_PEOPLE_AT_ONCE = 3;

    public function __construct(
        public RegistrationQuestionAsked $asked,
        // As typed, or as it is kept
        public RegistrationOwnAnswer $answer,
        public bool $isNeeded,
        // Translation key of what is wrong
        public null|string $error = null,
        // The round it comes with is not ticked
        public bool $isHidden = false,
        // "Your registration": as the page showed it first
        public null|RegistrationOwnAnswer $shown = null,
        // As it is kept
        private RegistrationOwnAnswer $kept = new RegistrationOwnAnswer(),
        // "I don't know yet" is an answer
        public bool $offersNotKnownYet = false,
        // The pair or team they are in already: only its name is left to say
        public null|PersonsTeam $team = null,
    ) {
    }

    public function id(): string
    {
        return RegistrationQuestionRefusal::fieldOf($this->asked->question->id);
    }

    /**
     * What the words of its mistake need: the name somebody else gave their pair or team meanwhile. A player's text, escaped like any other
     *
     * @return array<string, string>
     */
    public function errorParameters(): array
    {
        return $this->team !== null ? ['%name%' => $this->team->nameToChange] : [];
    }

    /**
     * What can be chosen, and what they chose before it was put aside
     *
     * @return list<RegistrationQuestionOption>
     */
    public function options(): array
    {
        return array_values(array_filter(
            $this->asked->question->options,
            fn (RegistrationQuestionOption $option): bool => $option->isAside === false || in_array($option->id, $this->kept->optionIds, true),
        ));
    }

    /** Only one of a list: several are always ticks */
    public function isSelect(): bool
    {
        return $this->asked->question->kind === RegistrationQuestionKind::OneOfList && count($this->options()) > self::MOST_MARKS;
    }

    public function standsBesideEachOther(): bool
    {
        return array_all($this->options(), static fn (RegistrationQuestionOption $option): bool => mb_strlen($option->label) <= self::SHORT_OPTION);
    }

    public function isPair(): bool
    {
        return ($this->asked->rounds[0]->category ?? null) === RoundCategory::Duo;
    }

    public function peopleAtOnce(): int
    {
        $most = max($this->asked->question->maxPeople, count($this->answer->people));

        return $most <= self::MOST_PEOPLE_AT_ONCE ? max($most, 1) : max(self::MOST_PEOPLE_AT_ONCE, count($this->answer->people));
    }

    /** Whether the name of the pair or team they are in is theirs to change */
    public function isTeamNameOpen(): bool
    {
        return $this->team !== null && $this->team->isNameOpen && $this->asked->question->asksTeamName;
    }

    /**
     * The places in their pair or team nobody has yet
     *
     * @return list<int> their numbers after whoever is in it
     */
    public function freePlaces(): array
    {
        $mates = count($this->team->mates ?? []);

        return $this->team !== null && $this->asked->question->asksPeople && $mates < $this->asked->question->maxPeople
            ? range($mates + 1, $this->asked->question->maxPeople)
            : [];
    }

    /**
     * @return list<string> the words of what they chose, in the list's order
     */
    public function chosenWords(): array
    {
        return array_values(array_map(
            static fn (RegistrationQuestionOption $option): string => $option->label,
            array_filter($this->options(), fn (RegistrationQuestionOption $option): bool => in_array($option->id, $this->answer->optionIds, true)),
        ));
    }
}
