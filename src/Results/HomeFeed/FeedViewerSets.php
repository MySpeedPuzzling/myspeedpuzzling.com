<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

use SpeedPuzzling\Web\Value\PuzzleCardLines;

/**
 * The viewer's own times on each puzzle they solved (GetFeedViewerSets): the best solo one for "You: 41:12" on somebody else's
 * finish of one of them (docs/features/home-feed/ranking.md), and what the puzzle's card needs to know beforehand. Read live,
 * never cached.
 */
readonly final class FeedViewerSets
{
    /**
     * @param array<string, int> $bestSeconds puzzle id => the viewer's best solo time on it
     * @param array<string, PuzzleCardLines> $cardLines puzzle id => how high the viewer's box on its card is, of every puzzle they
     *     have a time on, whatever kind (docs/features/puzzle-card.md "What a list says")
     */
    public function __construct(
        public array $bestSeconds = [],
        public array $cardLines = [],
    ) {
    }

    public function bestSecondsOn(null|string $puzzleId): null|int
    {
        return $puzzleId !== null ? ($this->bestSeconds[$puzzleId] ?? null) : null;
    }
}
