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

    /** Pieces bands of the unsolved pile: key => [from, to] (null = no end) */
    public const array BANDS = [
        'under_500' => [0, 499],
        '500_999' => [500, 999],
        '1000_1499' => [1000, 1499],
        '1500_2999' => [1500, 2999],
        '3000_more' => [3000, null],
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
