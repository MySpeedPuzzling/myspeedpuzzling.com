<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What became of the official times saved together, by their rows (OfficialTimeChoice::key()) - carried to the list after
 * the save in the session, for one answer
 */
readonly final class SavedOfficialTimes
{
    // With the event's id behind it
    public const string SESSION_KEY = 'own_official_times_saved_';

    /**
     * @param list<string> $added
     * @param list<string> $notAdded
     */
    public function __construct(
        public array $added = [],
        public array $notAdded = [],
        // The page stood open too long (its token is no longer valid): nothing was saved, the ticks are sent again
        public bool $sentTooLate = false,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->added === [] && $this->notAdded === [] && $this->sentTooLate === false;
    }

    /**
     * @return array{added: list<string>, notAdded: list<string>, sentTooLate: bool}
     */
    public function toArray(): array
    {
        return ['added' => $this->added, 'notAdded' => $this->notAdded, 'sentTooLate' => $this->sentTooLate];
    }

    public static function fromArray(mixed $value): self
    {
        if (is_array($value) === false) {
            return new self();
        }

        return new self(self::keys($value['added'] ?? null), self::keys($value['notAdded'] ?? null), ($value['sentTooLate'] ?? null) === true);
    }

    /**
     * @return list<string>
     */
    private static function keys(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }
}
