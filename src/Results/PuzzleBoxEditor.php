<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PuzzleBoxPlace;

/**
 * What the moderators' card and the box editor show: the box with its puzzles in order, ticked or left out.
 */
readonly final class PuzzleBoxEditor
{
    /**
     * @param null|string $boxId An existing box the puzzles join
     * @param list<PuzzleBoxPlace> $places
     * @param array<string, PuzzleOverview> $puzzles By id
     * @param list<string> $leftOut Ids of the puzzles that are not ticked
     */
    public function __construct(
        public null|string $boxId,
        public string $name,
        public int $puzzlesCount,
        public array $places,
        public array $puzzles,
        public null|string $ean = null,
        public array $leftOut = [],
    ) {
    }

    /**
     * @return list<string> Barcodes at least two of the puzzles carry
     */
    public function sharedBarcodes(): array
    {
        $carriers = [];

        foreach ($this->puzzles as $puzzle) {
            foreach (array_unique(array_filter(array_map(trim(...), explode(',', $puzzle->puzzleEan ?? '')))) as $code) {
                $carriers[$code] = ($carriers[$code] ?? 0) + 1;
            }
        }

        return array_map(strval(...), array_keys(array_filter($carriers, static fn (int $count): bool => $count > 1)));
    }

    public function sameBrand(): bool
    {
        return count(array_unique(array_map(static fn (PuzzleOverview $puzzle): string => $puzzle->manufacturerId, $this->puzzles))) === 1;
    }

    public function samePieces(): bool
    {
        return count(array_unique(array_map(static fn (PuzzleOverview $puzzle): int => $puzzle->piecesCount, $this->puzzles))) === 1;
    }

    /**
     * A puzzle bigger than the others may be all of them as one picture.
     */
    public function mayBeWhole(string $puzzleId): bool
    {
        $pieces = array_map(static fn (PuzzleOverview $puzzle): int => $puzzle->piecesCount, $this->puzzles);

        return count($pieces) > 2 && ($this->puzzles[$puzzleId]->piecesCount ?? 0) === max($pieces) && min($pieces) < max($pieces);
    }
}
