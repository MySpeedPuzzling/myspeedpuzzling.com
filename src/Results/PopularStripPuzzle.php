<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PopularChipKind;

/**
 * A small card of a strip (picture, name, brand, one figure): the puzzle's players this week (Trending, At events this
 * week). Trending cards carry `trending` = PopularChipKind::NewThisWeek (nobody in the 4 weeks before) or
 * PopularChipKind::Trending, and `before` = its players in the 4 weeks before the week (the reason line "usually M a
 * week" - usualWeek()).
 */
readonly final class PopularStripPuzzle
{
    public function __construct(
        public PuzzleOverview $puzzle,
        public int $figure,
        public null|PopularChipKind $trending = null,
        public null|int $before = null,
    ) {
    }

    /**
     * The puzzle's usual week before this one: its players in the 4 weeks before / 4, rounded - 0 = under one a week
     * (fewer than 4 in those 4 weeks)
     */
    public function usualWeek(): int
    {
        $before = $this->before ?? 0;

        return $before < 4 ? 0 : (int) round($before / 4);
    }
}
