<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

/**
 * A drawn "Puzzled" share card (PuzzledCardRenderer): the encoded bytes and the lines of text on it.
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
    ) {
    }
}
