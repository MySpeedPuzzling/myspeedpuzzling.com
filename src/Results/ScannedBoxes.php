<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What the add form's script learns about a scanned barcode (ScannedBoxesForForm).
 */
readonly final class ScannedBoxes
{
    /**
     * @param list<PuzzleOverview> $puzzles Everything there is to pick, the puzzles of the boxes first
     * @param list<ScannedBoxChoice> $boxes
     * @param bool $toldApart A moderator said the puzzles come in separate boxes
     */
    public function __construct(
        public array $puzzles,
        public array $boxes = [],
        public bool $toldApart = false,
    ) {
    }
}
