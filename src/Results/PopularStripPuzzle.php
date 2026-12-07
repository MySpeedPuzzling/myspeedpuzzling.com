<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PopularChipKind;

/**
 * A small card of a strip (picture, name, brand, one figure). `figure` is what the strip counts: players in the window
 * (Rising, New in the catalogue, At events this week) or players who wished for it (Most wanted). Rising cards carry
 * `rising` = PopularChipKind::NewThisWeek (nobody in the 4 weeks before) or PopularChipKind::Rising.
 */
readonly final class PopularStripPuzzle
{
    public function __construct(
        public PuzzleOverview $puzzle,
        public int $figure,
        public null|PopularChipKind $rising = null,
    ) {
    }
}
