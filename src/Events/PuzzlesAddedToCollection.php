<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Events;

/**
 * Puzzles came into a collection of a player - one, or all of one save (MergedDomainEvent): the item records its own, the
 * listeners get them together.
 */
readonly final class PuzzlesAddedToCollection implements MergedDomainEvent
{
    public function __construct(
        public string $playerId,
        /** @var non-empty-list<string> */
        public array $puzzleIds,
        // Into the player's own puzzles, or onto a list that says nothing about what they have (OwnedCollectionItem)
        public bool $countsAsOwned,
    ) {
    }

    public function mergeKey(): string
    {
        return $this->playerId . ($this->countsAsOwned ? '|owned' : '|listed');
    }

    public function mergedWith(array $others): self
    {
        $puzzleIds = $this->puzzleIds;

        foreach ($others as $other) {
            if ($other instanceof self && $other->mergeKey() === $this->mergeKey()) {
                array_push($puzzleIds, ...$other->puzzleIds);
            }
        }

        return new self($this->playerId, array_values(array_unique($puzzleIds)), $this->countsAsOwned);
    }
}
