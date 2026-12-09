<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

/**
 * The viewer's best solo time on each puzzle they solved (GetFeedViewerSets) - "You: 41:12" on somebody else's finish of
 * one of them (docs/features/home-feed/ranking.md). Read live, never cached.
 */
readonly final class FeedViewerSets
{
    /**
     * @param array<string, int> $bestSeconds puzzle id => the viewer's best solo time on it
     */
    public function __construct(
        public array $bestSeconds = [],
    ) {
    }

    public function bestSecondsOn(null|string $puzzleId): null|int
    {
        return $puzzleId !== null ? ($this->bestSeconds[$puzzleId] ?? null) : null;
    }
}
