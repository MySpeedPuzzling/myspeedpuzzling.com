<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * One finished puzzle of a To do or Ordered list, for its owner's "Done" section alone (GetDoneCollectionItems).
 */
readonly final class DoneCollectionItem
{
    public function __construct(
        public string $collectionItemId,
        public string $puzzleId,
        public string $puzzleName,
        public null|string $manufacturerName,
        public int $piecesCount,
        public null|string $image,
        public null|float $imageRatio,
        public DateTimeImmutable $doneAt,
    ) {
    }
}
