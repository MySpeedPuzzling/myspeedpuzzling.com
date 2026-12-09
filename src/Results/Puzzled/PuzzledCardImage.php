<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

use SpeedPuzzling\Web\Value\PuzzledCardStyle;

/**
 * A drawn "Puzzled" share card (PuzzledCardRenderer): the encoded bytes, the lines of text on it and the style it was
 * drawn in (From my puzzles without a cover picture is drawn as Light).
 */
readonly final class PuzzledCardImage
{
    /**
     * @param list<PuzzledCardText> $texts
     */
    public function __construct(
        public string $content,
        public string $mimeType,
        public array $texts,
        public PuzzledCardStyle $style,
    ) {
    }
}
