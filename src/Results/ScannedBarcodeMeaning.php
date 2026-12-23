<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What a scanned barcode stands for (GetScannedBarcodeMeaning, docs/features/multi-box/README.md "What a scan means"):
 * each box is one thing to have, and so is each puzzle that is in none of them.
 */
readonly final class ScannedBarcodeMeaning
{
    /**
     * @param list<PuzzleBoxView> $boxes
     * @param list<PuzzleOverview> $singles
     * @param bool $toldApart A moderator said the singles come in separate boxes
     */
    public function __construct(
        public array $boxes,
        public array $singles,
        public bool $toldApart = false,
    ) {
    }

    /**
     * The one box the barcode means - nothing to ask, all of it was scanned.
     */
    public function theBox(): null|PuzzleBoxView
    {
        return count($this->boxes) === 1 && $this->singles === [] ? $this->boxes[0] : null;
    }

    public function thePuzzle(): null|PuzzleOverview
    {
        return $this->boxes === [] && count($this->singles) === 1 ? $this->singles[0] : null;
    }

    /**
     * Several puzzles, and nobody said yet whether they come in one box - the person holding it knows.
     */
    public function isUndecided(): bool
    {
        return $this->boxes === [] && count($this->singles) > 1 && $this->toldApart === false;
    }
}
