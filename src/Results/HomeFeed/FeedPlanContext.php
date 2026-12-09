<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

/**
 * What the planner and the cards read besides the rows: the viewer, who they follow, their settings and their own
 * puzzles ("You: 41:12"). No clock: the same context and rows always give the same cards.
 */
readonly final class FeedPlanContext
{
    /**
     * @param array<string, true> $followedIds lowercase player ids
     */
    public function __construct(
        public null|string $viewerId = null,
        public array $followedIds = [],
        public FeedViewerSets $sets = new FeedViewerSets(),
        public FeedPreferences $preferences = new FeedPreferences(),
    ) {
    }

    public function isOwn(FeedCandidate $row): bool
    {
        return $this->viewerId !== null && $row->involves($this->viewerId);
    }

    public function isFollowed(FeedCandidate $row): bool
    {
        return $this->followedIds !== [] && $row->involvesAnyOf($this->followedIds);
    }
}
