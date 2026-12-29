<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * A puzzle's box picture for moderators: who added it and when. Who is null once that account is deleted.
 */
readonly final class PuzzleBoxPictureRecord
{
    public function __construct(
        public string $path,
        public DateTimeImmutable $addedAt,
        public null|string $addedById,
        public null|string $addedByName,
        public null|string $addedByCode,
    ) {
    }
}
