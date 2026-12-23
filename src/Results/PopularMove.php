<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PopularWindow;

/**
 * A popular row's movement against the previous window of the same length (docs/features/puzzle-overview/popular-puzzles.md
 * "Rank movement"): the week against the 7 days before it, the month against the 30 days before. Places gained
 * (negative = lost) or "New" - not in that window's top 100. Rendered like the MSP rating ladder's movement
 * (puzzle/_popular_move.html.twig, the `.lb-move-*` look).
 */
readonly final class PopularMove
{
    public function __construct(
        public PopularWindow $window,
        public bool $isNew,
        public int $placesGained = 0,
    ) {
    }

    public static function between(int $rank, null|int $previousRank, PopularWindow $window): self
    {
        if ($previousRank === null) {
            return new self($window, isNew: true);
        }

        return new self($window, isNew: false, placesGained: $previousRank - $rank);
    }

    /**
     * The same place shows no change, only screen readers hear it
     */
    public function isVisible(): bool
    {
        return $this->isNew || $this->placesGained !== 0;
    }
}
