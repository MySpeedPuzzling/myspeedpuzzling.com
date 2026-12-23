<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Results\ScannedBarcodeMeaning;

/**
 * The one place that decides whether a scanned barcode is a box, one of several boxes, or just puzzles - for the add form,
 * Multiscan and collections alike.
 */
readonly final class GetScannedBarcodeMeaning
{
    public function __construct(
        private GetPuzzleBoxes $getPuzzleBoxes,
        private GetPuzzleBoxAnswers $getPuzzleBoxAnswers,
    ) {
    }

    /**
     * @param list<PuzzleOverview> $puzzles What the catalogue has under this barcode
     */
    public function of(string $ean, array $puzzles): ScannedBarcodeMeaning
    {
        $boxes = $this->getPuzzleBoxes->ofBarcode($ean, array_map(static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId, $puzzles));
        $inBoxes = [];

        foreach ($boxes as $box) {
            foreach ([...$box->puzzles, ...$box->wholes] as $puzzle) {
                $inBoxes[$puzzle->puzzleId] = true;
            }
        }

        $singles = array_values(array_filter($puzzles, static fn (PuzzleOverview $puzzle): bool => isset($inBoxes[$puzzle->puzzleId]) === false));

        return new ScannedBarcodeMeaning(
            boxes: $boxes,
            singles: $singles,
            toldApart: count($singles) > 1 && $this->getPuzzleBoxAnswers->areSeparate(array_map(static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId, $singles)),
        );
    }
}
