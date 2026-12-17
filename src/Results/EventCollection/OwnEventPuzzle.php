<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\EventCollection;

/**
 * A puzzle the viewer themselves added to an event's collection
 */
readonly final class OwnEventPuzzle
{
    public function __construct(
        public string $entryId,
        public string $puzzleId,
        public string $puzzleName,
        public null|string $manufacturerName,
        public int $piecesCount,
        public null|string $image,
        public null|float $imageRatio,
    ) {
    }
}
