<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What came of an approved suggestion about a box, in the values the box got - so whoever suggested it reads what went in
 * and not that their words were taken as they wrote them (PuzzleBoxProposal::wentIn()).
 */
readonly final class PuzzleBoxWentIn
{
    /**
     * @param bool $withChanges The moderator changed or left out a part of it
     * @param null|string $name Null = the main name was not suggested, or stayed as it was. The same for the others
     * @param list<PuzzleBoxPlace> $added
     * @param list<string> $removed Puzzle ids
     */
    public function __construct(
        public bool $withChanges,
        public null|string $name = null,
        public null|PuzzleNames $otherNames = null,
        // Said only together with $otherNames, null = English or not known
        public null|string $nameLanguage = null,
        public null|int $puzzlesCount = null,
        public array $added = [],
        public array $removed = [],
    ) {
    }

    public function isNothing(): bool
    {
        return $this->name === null && $this->otherNames === null && $this->puzzlesCount === null && $this->added === [] && $this->removed === [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'withChanges' => $this->withChanges,
            'name' => $this->name,
            'otherNames' => $this->otherNames?->toArray(),
            'nameLanguage' => $this->nameLanguage,
            'puzzlesCount' => $this->puzzlesCount,
            'added' => array_map(static fn (PuzzleBoxPlace $place): array => ['puzzleId' => $place->puzzleId, 'label' => $place->label], $this->added),
            'removed' => $this->removed,
        ];
    }

    /**
     * @param array<string, mixed> $stored
     */
    public static function fromArray(array $stored): self
    {
        $name = $stored['name'] ?? null;
        $otherNames = $stored['otherNames'] ?? null;
        $nameLanguage = $stored['nameLanguage'] ?? null;
        $puzzlesCount = $stored['puzzlesCount'] ?? null;
        $removed = $stored['removed'] ?? null;

        return new self(
            withChanges: ($stored['withChanges'] ?? false) === true,
            name: is_string($name) ? $name : null,
            otherNames: is_array($otherNames) ? PuzzleNames::fromArray($otherNames) : null,
            nameLanguage: is_string($nameLanguage) ? $nameLanguage : null,
            puzzlesCount: is_int($puzzlesCount) ? $puzzlesCount : null,
            added: PuzzleBoxPlace::fromStored($stored['added'] ?? null),
            removed: is_array($removed) ? array_values(array_filter($removed, is_string(...))) : [],
        );
    }
}
