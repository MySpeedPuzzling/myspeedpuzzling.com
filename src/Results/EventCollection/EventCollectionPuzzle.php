<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\EventCollection;

use SpeedPuzzling\Web\Value\PuzzleNames;

/**
 * One puzzle of an event's collection with everybody who brings it
 */
readonly final class EventCollectionPuzzle
{
    /**
     * @param non-empty-list<EventCollectionBringer> $bringers the first to add it first
     */
    public function __construct(
        public string $puzzleId,
        public string $puzzleName,
        public PuzzleNames $puzzleAlternativeNames,
        public null|string $manufacturerName,
        public int $piecesCount,
        public null|string $image,
        public null|float $imageRatio,
        public array $bringers,
    ) {
    }

    /**
     * The viewer's own entry, when they bring it too
     */
    public function mine(): null|EventCollectionBringer
    {
        return array_find($this->bringers, static fn (EventCollectionBringer $bringer): bool => $bringer->isMine);
    }
}
