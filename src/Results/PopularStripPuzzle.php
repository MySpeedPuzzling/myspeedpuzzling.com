<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PopularChipKind;

/**
 * A small card of a strip (picture, name, brand, one figure): the puzzle's players this week (Trending, At events this
 * week). Trending cards carry `trending` = PopularChipKind::NewThisWeek (nobody in the 4 weeks before) or
 * PopularChipKind::Trending.
 */
readonly final class PopularStripPuzzle
{
    public function __construct(
        public PuzzleOverview $puzzle,
        public int $figure,
        public null|PopularChipKind $trending = null,
    ) {
    }
}
