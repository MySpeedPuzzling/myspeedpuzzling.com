<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The answer to one of the organiser's own questions - as sent, or as it is kept once RegistrationQuestion::read() read it.
 * An empty one is "no answer": it is never kept.
 */
readonly final class RegistrationOwnAnswer
{
    public function __construct(
        // The words, the digits of a number, `yes` / `no`, or the name of the pair or team
        public string $text = '',
        /** @var list<string> */
        public array $optionIds = [],
        /** @var list<string> names of other puzzlers */
        public array $people = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->text === '' && $this->optionIds === [] && $this->people === [];
    }

    public function equals(self $other): bool
    {
        return $this->text === $other->text && $this->optionIds === $other->optionIds && $this->people === $other->people;
    }
}
