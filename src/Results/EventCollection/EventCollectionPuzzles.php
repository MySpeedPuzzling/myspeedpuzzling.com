<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\EventCollection;

/**
 * The newest puzzles of an event's collection, and how many there are in all - for this viewer
 */
readonly final class EventCollectionPuzzles
{
    /**
     * @param list<EventCollectionPuzzle> $puzzles
     */
    public function __construct(
        public array $puzzles,
        public int $total,
    ) {
    }
}
