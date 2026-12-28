<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleSearchKeys;

/**
 * A box with several puzzles as anybody may see it: only puzzles that are not secret (GetPuzzleBoxes), so its numbers
 * never tell that one more is hidden.
 */
readonly final class PuzzleBoxView
{
    // Up to this many puzzles are pictures; more (an advent calendar) are numbers
    public const int MAX_PICTURES = 6;

    /**
     * @param list<PuzzleInBox> $puzzles The ones inside, in the order of the box
     * @param list<PuzzleInBox> $wholes "All of them as one picture"
     */
    public function __construct(
        public string $boxId,
        public string $name,
        public array $puzzles,
        public array $wholes,
        // The photo of the box, null also while one of its puzzles is hidden
        public null|string $image = null,
        // How many of those inside the catalogue does not have yet - 0 while one is hidden
        public int $missing = 0,
        // How many the box holds. Only to be said together with $missing: alone it may tell of a hidden one
        public int $inside = 0,
        public PuzzleNames $alternativeNames = new PuzzleNames(),
        // Of the main name when it is not English
        public null|string $nameLanguage = null,
    ) {
    }

    /**
     * Every name folded, a line each - what the search field of a collection compares (search_fold.js)
     */
    public function searchNames(): string
    {
        return PuzzleSearchKeys::names($this->name, $this->alternativeNames);
    }

    /**
     * The first of these boxes each puzzle is in, "all of them as one picture" too.
     *
     * @param list<self> $boxes
     * @return array<string, self>
     */
    public static function byPuzzle(array $boxes): array
    {
        $byPuzzle = [];

        foreach ($boxes as $box) {
            foreach ([...$box->puzzles, ...$box->wholes] as $puzzle) {
                $byPuzzle[$puzzle->puzzleId] ??= $box;
            }
        }

        return $byPuzzle;
    }

    public function count(): int
    {
        return count($this->puzzles);
    }

    public function showsPictures(): bool
    {
        return $this->count() <= self::MAX_PICTURES;
    }

    public function columns(): int
    {
        return $this->count() > 5 ? 3 : max(1, $this->count());
    }

    /**
     * "500 pieces each" - null when they differ.
     */
    public function piecesEach(): null|int
    {
        $pieces = array_values(array_unique(array_map(static fn (PuzzleInBox $puzzle): int => $puzzle->piecesCount, $this->puzzles)));

        return count($pieces) === 1 ? $pieces[0] : null;
    }

    public function brandName(): null|string
    {
        $brands = array_values(array_unique(array_map(static fn (PuzzleInBox $puzzle): null|string => $puzzle->brandName, [...$this->puzzles, ...$this->wholes])));

        return count($brands) === 1 ? $brands[0] : null;
    }

    /**
     * @return list<string>
     */
    public function puzzleIds(): array
    {
        return array_map(static fn (PuzzleInBox $puzzle): string => $puzzle->puzzleId, $this->puzzles);
    }

    public function solvedCount(UserPuzzleStatuses $statuses): int
    {
        return count(array_filter($this->puzzles, static fn (PuzzleInBox $puzzle): bool => $statuses->isSolved($puzzle->puzzleId)));
    }

    /**
     * "2" of "2 of 4" - null for a puzzle that is not one of those inside.
     */
    public function numberOf(string $puzzleId): null|int
    {
        foreach ($this->puzzles as $puzzle) {
            if ($puzzle->puzzleId === $puzzleId) {
                return $puzzle->number;
            }
        }

        return null;
    }
}
