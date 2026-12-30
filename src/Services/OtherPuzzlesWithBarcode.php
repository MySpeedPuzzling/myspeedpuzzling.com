<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Results\PuzzleOverview;

/**
 * The puzzles a scanned barcode is on already, to be shown to the player who scanned it for another puzzle ("Is it the same
 * puzzle?", docs/features/puzzles-needing-improvement.md). Only what everybody may see: a puzzle that is hidden, or whose picture
 * is, is left out for everybody, its organisers too - its barcode would give it away.
 */
readonly final class OtherPuzzlesWithBarcode
{
    public function __construct(
        private SearchPuzzle $searchPuzzle,
    ) {
    }

    /**
     * @return list<PuzzleOverview>
     */
    public function than(string $puzzleId, string $ean): array
    {
        return array_values(array_filter(
            $this->searchPuzzle->allByEan($ean),
            static fn (PuzzleOverview $puzzle): bool => $puzzle->puzzleId !== strtolower($puzzleId),
        ));
    }

    /**
     * The one of them the player said it is - null when the barcode is not on it (any more), or it is not for everybody to see.
     */
    public function one(string $puzzleId, string $ean, string $otherPuzzleId): null|PuzzleOverview
    {
        return array_find($this->than($puzzleId, $ean), static fn (PuzzleOverview $puzzle): bool => $puzzle->puzzleId === strtolower($otherPuzzleId));
    }
}
