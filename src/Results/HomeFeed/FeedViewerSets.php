<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

/**
 * What the viewer's own history says about a row of the feed (GetFeedViewerSets, one statement per first page):
 * puzzles they solved (with their best solo time - "You: 41:12"), people they puzzled with in a pair or team, their
 * wishlist and collection, and the piece counts they usually solve. Read live, never cached (docs/features/home-feed/ranking.md).
 */
readonly final class FeedViewerSets
{
    /**
     * @param array<string, null|int> $solved puzzle id => the viewer's best solo time on it (null: solved, no solo time)
     * @param array<string, true> $partners player ids (not hidden from the viewer)
     * @param array<string, true> $wishlist puzzle ids
     * @param array<string, true> $owned puzzle ids
     */
    public function __construct(
        public array $solved = [],
        public array $partners = [],
        public array $wishlist = [],
        public array $owned = [],
        // The viewer's usual piece counts: p10 … p90 of what they solved
        public null|int $piecesFrom = null,
        public null|int $piecesTo = null,
    ) {
    }

    public function hasSolved(null|string $puzzleId): bool
    {
        return $puzzleId !== null && array_key_exists($puzzleId, $this->solved);
    }

    public function bestSecondsOn(null|string $puzzleId): null|int
    {
        return $puzzleId !== null ? ($this->solved[$puzzleId] ?? null) : null;
    }
}
