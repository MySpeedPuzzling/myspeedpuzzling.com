<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PiecesRange;

/**
 * A player's results of one kind at one size (a class of piece counts, 500 = 495-505)
 */
readonly final class ProfileSize
{
    public function __construct(
        /** 'solo' | 'duo' | 'group', as the results' address says it (PlayerSolvedPuzzles::$category) */
        public string $category,
        public int $pieces,
        /** Every result, with a time or without: what the results list under Solo at this size */
        public int $results,
        /** Of these with a time that counts */
        public int $timed = 0,
        public null|int $usual = null,
        public null|int $fastest = null,
    ) {
    }

    /**
     * The size as the results' filter takes it
     */
    public function piecesParam(): string
    {
        return PiecesRange::ofClass($this->pieces)->toParam();
    }
}
