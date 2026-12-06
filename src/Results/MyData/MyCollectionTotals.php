<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\MyData;

/**
 * The totals strip of My data's Puzzles tab (docs/features/collections/home-collection/README.md "Owner tools"): the
 * player's puzzles in the chosen collection (or all of them), each puzzle once - a puzzle in two collections is one
 * puzzle, its copies the larger number of the two.
 */
readonly final class MyCollectionTotals
{
    /**
     * @param list<array{name: string, puzzles: int}> $unsolvedBrands the brands with the most unsolved puzzles, most first
     * @param array<string, int> $unsolvedPieces unsolved puzzles per pieces band (MyCollectionTotals::BANDS), every band
     */
    public function __construct(
        public int $puzzles,
        public int $copies,
        public int $pieces,
        public int $solved,
        public array $unsolvedBrands = [],
        public array $unsolvedPieces = [],
    ) {
    }

    /**
     * Pieces bands of the unsolved pile: key => [from, to] (null = no end). The keys start with a letter - YAML reads a
     * translation key like `500_999` as the number 500999
     */
    public const array BANDS = [
        'under_500' => [0, 499],
        'from_500' => [500, 999],
        'from_1000' => [1000, 1499],
        'from_1500' => [1500, 2999],
        'from_3000' => [3000, null],
    ];

    public function unsolved(): int
    {
        return $this->puzzles - $this->solved;
    }

    public function solvedPercent(): int
    {
        return $this->puzzles === 0 ? 0 : (int) floor($this->solved * 100 / $this->puzzles);
    }
}
