<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The whole box somebody offers, as anybody may see it (GetOfferedBoxes, docs/features/multi-box/README.md "What an offer of a
 * box shows"): only puzzles that are neither hidden nor have a hidden picture, for its seller too, and never how many there are
 * besides them - a hidden one and one nobody has added yet look the same.
 */
readonly final class OfferedBox
{
    // Up to this many are shown by picture and name, as on the box's own page
    public const int MAX_PICTURES = PuzzleBoxView::MAX_PICTURES;

    /**
     * @param list<PuzzleInBox> $puzzles in the order of the box
     */
    public function __construct(
        public string $name,
        public array $puzzles,
        // The photo of the box, null also while it would show a hidden puzzle
        public null|string $image = null,
        // Null while the box has no page of its own
        public null|string $boxId = null,
    ) {
    }

    public function count(): int
    {
        return count($this->puzzles);
    }

    /**
     * The number to say: one puzzle of a box would tell that there are others
     */
    public function saidCount(): null|int
    {
        return $this->count() > 1 ? $this->count() : null;
    }

    public function showsPictures(): bool
    {
        return $this->puzzles !== [] && $this->count() <= self::MAX_PICTURES;
    }

    /**
     * The one picture where there is room for one only
     */
    public function picture(): null|string
    {
        return $this->image ?? array_find($this->puzzles, static fn (PuzzleInBox $puzzle): bool => $puzzle->puzzleImage !== null)?->puzzleImage;
    }

    /**
     * Every number of pieces once, the smallest first
     *
     * @return list<int>
     */
    public function pieces(): array
    {
        $pieces = array_values(array_unique(array_map(static fn (PuzzleInBox $puzzle): int => $puzzle->piecesCount, $this->puzzles)));
        sort($pieces);

        return $pieces;
    }

    /**
     * Every brand once, in the order of the box
     *
     * @return list<string>
     */
    public function brands(): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (PuzzleInBox $puzzle): null|string => $puzzle->brandName, $this->puzzles), static fn (null|string $brand): bool => $brand !== null && $brand !== '')));
    }

    /**
     * @return list<string>
     */
    public function puzzleNames(): array
    {
        return array_map(static fn (PuzzleInBox $puzzle): string => $puzzle->puzzleName, $this->puzzles);
    }

    /**
     * @return list<string>
     */
    public function puzzleIds(): array
    {
        return array_map(static fn (PuzzleInBox $puzzle): string => $puzzle->puzzleId, $this->puzzles);
    }
}
