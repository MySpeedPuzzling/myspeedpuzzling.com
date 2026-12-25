<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class FirstTryPuzzle
{
    public function __construct(
        public string $puzzleId,
        public string $name,
        public string $manufacturerName,
        public int $piecesCount,
        public null|string $image,
        public null|float $imageRatio = null,
        /** Its picture is held back until a date: the pages show neither a picture nor a link to it */
        public bool $imageHidden = false,
    ) {
    }
}
