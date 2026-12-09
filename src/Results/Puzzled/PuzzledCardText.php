<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

/**
 * One line of text a "Puzzled" card drew (PuzzledCardRenderer): what, in which weight and size, where (its box: left,
 * top, measured width, line height) and in which ink - what the image checks read (fit, safe zones, glyphs, contrast).
 */
readonly final class PuzzledCardText
{
    public function __construct(
        public string $text,
        public string $weight,
        public float $size,
        public float $x,
        public float $top,
        public float $width,
        public float $height,
        public float $maxWidth,
        public string $ink,
        // The text was cut to fit (only a player's name may be)
        public bool $shortened,
    ) {
    }
}
