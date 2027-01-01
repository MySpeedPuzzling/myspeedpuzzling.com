<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One bag of a big puzzle, a puzzle of its own (BagQuestion).
 */
readonly final class PuzzleBag
{
    public function __construct(
        public string $puzzleId,
        // "C", "3", or one word for its picture
        public string $mark,
        public int $piecesCount,
        public null|string $image,
        public string $manufacturerId,
    ) {
    }

    /**
     * Too long for the key of a letter
     */
    public function isWord(): bool
    {
        return mb_strlen($this->mark) > 3;
    }
}
