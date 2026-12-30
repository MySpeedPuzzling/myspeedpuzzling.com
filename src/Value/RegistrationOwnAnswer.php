<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The answer to one of the organiser's own questions - as sent, or as it is kept once RegistrationQuestion::read() read it.
 * An empty one is "no answer": it is never kept. "I don't know yet" is an answer without content: kept, and still to be filled in.
 */
readonly final class RegistrationOwnAnswer
{
    public function __construct(
        // The words, the digits of a number, `yes` / `no`, or the name of the pair or team
        public string $text = '',
        /** @var list<string> */
        public array $optionIds = [],
        /** @var list<RegistrationNamedPerson> other puzzlers */
        public array $people = [],
        // "I don't know yet" - only ever without content
        public bool $isNotKnownYet = false,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->isOpen() && $this->isNotKnownYet === false;
    }

    /** Not answered, or not known yet: the person can still fill it in, the organisers still wait for it */
    public function isOpen(): bool
    {
        return $this->text === '' && $this->optionIds === [] && $this->people === [];
    }

    public function equals(self $other): bool
    {
        return $this->text === $other->text && $this->optionIds === $other->optionIds && $this->namesTheSame($other) && $this->isNotKnownYet === $other->isNotKnownYet;
    }

    /** With the accounts: a name typed before and picked from the suggestions now is a change */
    public function namesTheSame(self $other): bool
    {
        return count($this->people) === count($other->people)
            && array_all($this->people, static fn (RegistrationNamedPerson $person, int $position): bool => $person->equals($other->people[$position]));
    }

    public function withText(string $text): self
    {
        return new self($text, $this->optionIds, $this->people, $this->isNotKnownYet);
    }

    /**
     * @param callable(RegistrationNamedPerson): RegistrationNamedPerson $change
     */
    public function withPeople(callable $change): self
    {
        return $this->people === [] ? $this : new self($this->text, $this->optionIds, array_map($change, $this->people), $this->isNotKnownYet);
    }
}
