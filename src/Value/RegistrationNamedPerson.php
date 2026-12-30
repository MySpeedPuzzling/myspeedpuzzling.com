<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Stringable;

/**
 * Another puzzler somebody names in their registration (docs/features/competitions-management/registration.md "Own questions"):
 * the words are the answer, the account behind them only helps the organisers to find the person. Whoever is named hears nothing, and
 * the one who names them never learns whether the account was kept.
 */
readonly final class RegistrationNamedPerson implements Stringable
{
    public function __construct(
        public string $name,
        // Picked from the suggestions - as sent, until RegistrationOwnQuestions looked at it
        public null|string $playerId = null,
    ) {
    }

    /**
     * @return list<self> names that were only typed
     */
    public static function typed(string ...$names): array
    {
        return array_map(static fn (string $name): self => new self($name), array_values($names));
    }

    public function equals(self $other): bool
    {
        return $this->name === $other->name && $this->playerId === $other->playerId;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
