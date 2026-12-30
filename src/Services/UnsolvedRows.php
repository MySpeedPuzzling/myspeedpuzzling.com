<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetBorrowedPuzzles;
use SpeedPuzzling\Web\Query\GetUnsolvedPuzzles;
use SpeedPuzzling\Web\Results\UnsolvedPuzzleItem;

/**
 * The rows of "Unsolved puzzles": what is borrowed first, then one's own. A puzzle that is both has a row for each
 * (UnsolvedPuzzleItem::rowKey()), and one borrowed from two people as well.
 */
readonly final class UnsolvedRows
{
    public function __construct(
        private GetUnsolvedPuzzles $getUnsolvedPuzzles,
        private GetBorrowedPuzzles $getBorrowedPuzzles,
    ) {
    }

    /**
     * @return list<UnsolvedPuzzleItem>
     */
    public function all(string $playerId): array
    {
        return [...$this->getBorrowedPuzzles->unsolvedByHolderId($playerId), ...$this->getUnsolvedPuzzles->byPlayerId($playerId)];
    }

    /**
     * What the list holds of one puzzle now
     *
     * @return list<UnsolvedPuzzleItem>
     */
    public function ofPuzzle(string $playerId, string $puzzleId): array
    {
        $own = $this->getUnsolvedPuzzles->byPuzzleIdAndPlayerId($puzzleId, $playerId);

        return [...$this->getBorrowedPuzzles->unsolvedByHolderId($playerId, $puzzleId), ...($own === null ? [] : [$own])];
    }

    public function count(string $playerId): int
    {
        return $this->getBorrowedPuzzles->countUnsolvedByHolderId($playerId) + $this->getUnsolvedPuzzles->countByPlayerId($playerId);
    }
}
