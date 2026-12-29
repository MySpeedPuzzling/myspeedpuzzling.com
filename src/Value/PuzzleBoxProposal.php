<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a player suggests to change about a box. leftFor() is the one rule everything else asks: which parts of it are news
 * to the box as it is. The other names are a diff, never a replacement - a name somebody added meanwhile stays.
 */
readonly final class PuzzleBoxProposal
{
    /**
     * @param null|string $name Null = not suggested, like the number
     * @param list<PuzzleBoxPlace> $toAdd
     * @param list<string> $toRemove Puzzle ids
     */
    private function __construct(
        public null|string $name,
        public PuzzleNamesDiff $otherNames,
        public bool $changesLanguage,
        // The language as it should be when $changesLanguage, null = English or not known
        public null|string $language,
        public null|int $puzzlesCount,
        public array $toAdd,
        public array $toRemove,
    ) {
    }

    /**
     * @param null|PuzzleNames $otherNames The whole list as the player left it, null = names in other languages not suggested
     * @param PuzzleBoxNames $original What the player had in front of them
     * @param list<PuzzleBoxPlace> $toAdd
     * @param list<string> $toRemove
     */
    public static function of(
        null|string $name,
        null|PuzzleNames $otherNames,
        null|string $language,
        PuzzleBoxNames $original,
        null|int $puzzlesCount,
        array $toAdd,
        array $toRemove,
    ): self {
        $mainName = $name ?? $original->name;
        $language = LanguageTag::ofMainTitle($language);

        return new self(
            name: $name !== $original->name ? $name : null,
            otherNames: $otherNames !== null
                ? $otherNames->cleanedFor($mainName)->diff($original->others->cleanedFor($mainName))
                : new PuzzleNamesDiff([], [], []),
            changesLanguage: $otherNames !== null && $language !== $original->language,
            language: $language,
            puzzlesCount: $puzzlesCount,
            toAdd: $toAdd,
            toRemove: array_map(strtolower(...), $toRemove),
        );
    }

    public function isEmpty(): bool
    {
        return $this->changesNames() === false && $this->puzzlesCount === null && $this->toAdd === [] && $this->toRemove === [];
    }

    public function changesNames(): bool
    {
        return $this->name !== null || $this->changesOtherNames();
    }

    /**
     * Their language counts as one of them, as in the window.
     */
    public function changesOtherNames(): bool
    {
        return $this->changesLanguage || $this->otherNames->isEmpty() === false;
    }

    /**
     * @return list<string> Lower case
     */
    public function puzzleIds(): array
    {
        return array_values(array_unique([...self::idsOf($this->toAdd), ...$this->toRemove]));
    }

    /**
     * Its puzzles as they are today: one merged meanwhile is the puzzle it was merged into, one that is gone is left out.
     *
     * @param array<string, null|string> $currentIds Lower-case id => the puzzle it is now, null = gone
     */
    public function withCurrentPuzzles(array $currentIds): self
    {
        $toAdd = [];
        $toRemove = [];

        foreach ($this->toAdd as $place) {
            $id = $currentIds[strtolower($place->puzzleId)] ?? null;

            if ($id !== null) {
                $toAdd[$id] ??= new PuzzleBoxPlace($id, $place->label);
            }
        }

        foreach ($this->toRemove as $puzzleId) {
            $id = $currentIds[$puzzleId] ?? null;

            // "This one belongs in, that one does not", and they are one puzzle by now: it belongs in
            if ($id !== null && isset($toAdd[$id]) === false) {
                $toRemove[$id] = $id;
            }
        }

        return $this->with(toAdd: array_values($toAdd), toRemove: array_values($toRemove));
    }

    /**
     * What is news to this box - the rest drops out by itself.
     */
    public function leftFor(PuzzleBoxState $box): self
    {
        $mainName = $this->name ?? $box->names->name;
        $others = $box->names->others->cleanedFor($mainName);
        $othersLeft = $this->otherNames->applyTo($others)->cleanedFor($mainName)->toArray() !== $others->toArray();

        return new self(
            name: $this->name !== $box->names->name ? $this->name : null,
            otherNames: $othersLeft ? $this->otherNames : new PuzzleNamesDiff([], [], []),
            changesLanguage: $this->changesLanguage && $this->language !== $box->names->language,
            language: $this->language,
            puzzlesCount: $this->puzzlesCount !== $box->puzzlesCount ? $this->puzzlesCount : null,
            toAdd: array_values(array_filter($this->toAdd, static fn (PuzzleBoxPlace $place): bool => isset($box->places[strtolower($place->puzzleId)]) === false)),
            toRemove: array_values(array_filter($this->toRemove, static fn (string $puzzleId): bool => isset($box->places[$puzzleId]))),
        );
    }

    /**
     * What nobody else suggested yet. The names are one part: a new main name often moves the old one among the others, so
     * half of that would say something nobody meant.
     *
     * @param list<self> $waiting
     */
    public function notAmong(array $waiting): self
    {
        $namesWait = ($this->name === null || array_any($waiting, fn (self $other): bool => $other->name === $this->name))
            && ($this->changesLanguage === false || array_any($waiting, fn (self $other): bool => $other->changesLanguage && $other->language === $this->language))
            // The same names, not the same objects
            && ($this->otherNames->isEmpty() || array_any($waiting, fn (self $other): bool => $other->otherNames == $this->otherNames));

        return new self(
            name: $namesWait ? null : $this->name,
            otherNames: $namesWait ? new PuzzleNamesDiff([], [], []) : $this->otherNames,
            changesLanguage: $namesWait ? false : $this->changesLanguage,
            language: $this->language,
            puzzlesCount: array_any($waiting, fn (self $other): bool => $other->puzzlesCount === $this->puzzlesCount) ? null : $this->puzzlesCount,
            toAdd: array_values(array_filter($this->toAdd, static fn (PuzzleBoxPlace $place): bool => array_any(
                $waiting,
                static fn (self $other): bool => array_any($other->toAdd, static fn (PuzzleBoxPlace $there): bool => strtolower($there->puzzleId) === strtolower($place->puzzleId)
                    // "Day 7" is news when the other one did not say which day
                    && ($place->label === null || $place->label === $there->label)),
            ) === false)),
            toRemove: array_values(array_filter($this->toRemove, static fn (string $puzzleId): bool => array_any(
                $waiting,
                static fn (self $other): bool => in_array($puzzleId, $other->toRemove, true),
            ) === false)),
        );
    }

    /**
     * @param list<string> $puzzleIds Lower case
     */
    public function withoutAdding(array $puzzleIds): self
    {
        return $this->with(
            toAdd: array_values(array_filter($this->toAdd, static fn (PuzzleBoxPlace $place): bool => in_array(strtolower($place->puzzleId), $puzzleIds, true) === false)),
            toRemove: $this->toRemove,
        );
    }

    /**
     * What is left of it next to the part that was filed.
     */
    public function without(self $filed): self
    {
        return new self(
            name: $filed->changesNames() ? null : $this->name,
            otherNames: $filed->changesNames() ? new PuzzleNamesDiff([], [], []) : $this->otherNames,
            changesLanguage: $filed->changesNames() ? false : $this->changesLanguage,
            language: $this->language,
            puzzlesCount: $filed->puzzlesCount !== null ? null : $this->puzzlesCount,
            toAdd: array_values(array_filter($this->toAdd, static fn (PuzzleBoxPlace $place): bool => in_array(strtolower($place->puzzleId), self::idsOf($filed->toAdd), true) === false)),
            toRemove: array_values(array_diff($this->toRemove, $filed->toRemove)),
        );
    }

    /**
     * What of it a moderator puts into the box. A part they changed to something else counts, with their value: the
     * suggestion led to it. One they left as it was does not.
     */
    public function wentIn(PuzzleBoxState $before, PuzzleBoxState $after): PuzzleBoxWentIn
    {
        $suggested = $this->leftFor($before);
        $added = [];
        $removed = [];
        $withChanges = $suggested->leftFor($after)->isEmpty() === false;

        foreach ($suggested->toAdd as $place) {
            $there = $after->places[strtolower($place->puzzleId)] ?? null;

            if ($there !== null) {
                $added[] = new PuzzleBoxPlace(strtolower($there->puzzleId), $there->label);
                $withChanges = $withChanges || ($place->label !== null && $place->label !== $there->label);
            }
        }

        foreach ($suggested->toRemove as $puzzleId) {
            if (isset($after->places[$puzzleId]) === false) {
                $removed[] = $puzzleId;
            }
        }

        $otherNamesChanged = $after->names->others->toArray() !== $before->names->others->toArray() || $after->names->language !== $before->names->language;
        $othersWentIn = $suggested->changesOtherNames() && $otherNamesChanged;

        return new PuzzleBoxWentIn(
            withChanges: $withChanges,
            name: $suggested->name !== null && $after->names->name !== $before->names->name ? $after->names->name : null,
            otherNames: $othersWentIn ? $after->names->others : null,
            nameLanguage: $othersWentIn ? $after->names->language : null,
            puzzlesCount: $suggested->puzzlesCount !== null && $after->puzzlesCount !== $before->puzzlesCount ? $after->puzzlesCount : null,
            added: $added,
            removed: $removed,
        );
    }

    /**
     * @param list<PuzzleBoxPlace> $toAdd
     * @param list<string> $toRemove
     */
    private function with(array $toAdd, array $toRemove): self
    {
        return new self($this->name, $this->otherNames, $this->changesLanguage, $this->language, $this->puzzlesCount, $toAdd, $toRemove);
    }

    /**
     * @param list<PuzzleBoxPlace> $places
     * @return list<string>
     */
    private static function idsOf(array $places): array
    {
        return array_map(static fn (PuzzleBoxPlace $place): string => strtolower($place->puzzleId), $places);
    }
}
