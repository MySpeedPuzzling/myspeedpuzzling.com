<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\Uuid;

/**
 * The artists a form or an API sent for a puzzle, in order (docs/features/artists/README.md "Input contract"): each
 * value is an existing artist's id, or a typed name - with the picker's NEW_PREFIX for a name it offered to create,
 * or as plain text (the add form's `puzzle_artists[]`, the internal API). Nothing is looked up here: ArtistResolver
 * checks the ids, and turns the names into artists - the one place that does.
 *
 * Empty values are dropped, an id or a name (folded) sent twice counts once.
 */
readonly final class ArtistChoices
{
    // What the picker (artist_picker_controller.js) puts before a typed name it offers to create
    public const string NEW_PREFIX = 'new:';

    /**
     * @param list<ArtistChoice> $choices
     */
    public function __construct(
        public array $choices = [],
    ) {
    }

    /**
     * @param array<mixed> $values
     */
    public static function fromSubmitted(array $values): self
    {
        $choices = [];
        $seen = [];

        foreach ($values as $value) {
            if (is_string($value) === false) {
                continue;
            }

            $value = trim($value);

            if (str_starts_with($value, self::NEW_PREFIX)) {
                $choice = ArtistChoice::named(substr($value, strlen(self::NEW_PREFIX)));
            } elseif (Uuid::isValid($value)) {
                $choice = ArtistChoice::existing($value);
            } else {
                $choice = ArtistChoice::named($value);
            }

            if ($choice === null || isset($seen[$choice->key()])) {
                continue;
            }

            $seen[$choice->key()] = true;
            $choices[] = $choice;
        }

        return new self($choices);
    }

    /**
     * @param list<string> $names
     */
    public static function fromNames(array $names): self
    {
        return self::fromSubmitted(array_map(static fn (string $name): string => self::NEW_PREFIX . $name, $names));
    }

    /**
     * What a re-rendered form sends again - ids as they are, names with NEW_PREFIX.
     *
     * @return list<string>
     */
    public function toSubmitted(): array
    {
        return array_map(static fn (ArtistChoice $choice): string => $choice->toSubmitted(), $this->choices);
    }

    public function count(): int
    {
        return count($this->choices);
    }

    public function isEmpty(): bool
    {
        return $this->choices === [];
    }
}
