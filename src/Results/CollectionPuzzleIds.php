<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CollectionLook;

/**
 * One of the owner's collections with the puzzles in it - the collection filter of the owner's results
 * (docs/features/collections/solved-puzzles-collection-filter.md). `collectionId` null = the main collection.
 */
readonly final class CollectionPuzzleIds
{
    /**
     * @param list<string> $puzzleIds lower-case ids, each once
     */
    public function __construct(
        public null|string $collectionId,
        public null|string $name,
        public CollectionLook $look,
        public array $puzzleIds,
        public bool $beforeMain = false,
    ) {
    }

    public function isMain(): bool
    {
        return $this->collectionId === null;
    }
}
