<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\PuzzleNames;

readonly final class UnsolvedPuzzleItem implements PuzzleListRow
{
    public function __construct(
        public string $puzzleId,
        public string $puzzleName,
        public PuzzleNames $puzzleAlternativeNames,
        // The stored search keys - every name, every code, folded - that the list's search filter reads
        public null|string $searchNames,
        public null|string $searchCodes,
        public int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
        public null|float $imageRatio,
        public DateTimeImmutable $addedAt,
        public bool $isBorrowed,
        public null|string $borrowedFromPlayerId,
        public null|string $borrowedFromPlayerName,
        // The loan it is here by, null = the player's own puzzle
        public null|string $lentPuzzleId = null,
    ) {
    }

    /**
     * What the row is called on the page: a puzzle both borrowed and one's own has two of them. Always the loan's for a borrowed
     * one, whatever else the list holds, so an answer aims at the right row of a page opened long ago as well.
     */
    public function rowKey(): string
    {
        return $this->lentPuzzleId ?? $this->puzzleId;
    }
}
