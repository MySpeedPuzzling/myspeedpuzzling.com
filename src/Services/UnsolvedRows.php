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
     * The borrowed ones alone: few, so whoever asks for more than one thing reads them once and hands them on
     *
     * @return list<UnsolvedPuzzleItem>
     */
    public function borrowed(string $playerId): array
    {
        return $this->getBorrowedPuzzles->unsolvedByHolderId($playerId);
    }

    /**
     * @param null|list<UnsolvedPuzzleItem> $borrowed borrowed(), when it is at hand
     * @return list<UnsolvedPuzzleItem>
     */
    public function all(string $playerId, null|array $borrowed = null): array
    {
        return [...($borrowed ?? $this->borrowed($playerId)), ...$this->getUnsolvedPuzzles->byPlayerId($playerId)];
    }

    /**
     * The names of all() (UnsolvedPuzzleItem::rowKey()), in the same order
     *
     * @param list<UnsolvedPuzzleItem> $borrowed
     * @return list<string>
     */
    public function keysOf(string $playerId, array $borrowed): array
    {
        return [
            ...array_map(static fn (UnsolvedPuzzleItem $item): string => $item->rowKey(), $borrowed),
            ...$this->getUnsolvedPuzzles->puzzleIdsOf($playerId),
        ];
    }

    /**
     * These rows, in the order asked; what is not on the list (any more) is left out
     *
     * @param list<string> $keys
     * @param null|list<UnsolvedPuzzleItem> $borrowed
     * @return list<UnsolvedPuzzleItem>
     */
    public function ofKeys(string $playerId, array $keys, null|array $borrowed = null): array
    {
        $byKey = [];

        // Which of the keys are loans only they know
        foreach ([...($borrowed ?? $this->borrowed($playerId)), ...$this->getUnsolvedPuzzles->byPlayerId($playerId, $keys)] as $item) {
            $byKey[$item->rowKey()] = $item;
        }

        return array_values(array_filter(array_map(static fn (string $key): null|UnsolvedPuzzleItem => $byKey[$key] ?? null, $keys)));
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
