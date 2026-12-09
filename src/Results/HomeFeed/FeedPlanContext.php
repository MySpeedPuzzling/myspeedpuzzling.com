<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

use DateTimeImmutable;

/**
 * Everything the planner reads besides the rows - the viewer, their lists and settings, the seen mark and the country
 * baseline. No clock: the same context and rows always give the same plan (docs/features/home-feed/ranking.md).
 */
readonly final class FeedPlanContext
{
    /**
     * @param array<string, true> $followedIds lowercase player ids
     * @param array<string, true> $rareCountries countries with under one finish a day (lowercase codes)
     * @param array<string, true> $bigCountries countries with at least a tenth of all finishes (lowercase codes)
     */
    public function __construct(
        public null|string $viewerId = null,
        public array $followedIds = [],
        public null|string $viewerCountry = null,
        public FeedViewerSets $sets = new FeedViewerSets(),
        public FeedPreferences $preferences = new FeedPreferences(),
        // The seen mark as the visit began: cards are cut there and never cross it (null = one part)
        public null|DateTimeImmutable $seenUntil = null,
        public array $rareCountries = [],
        public array $bigCountries = [],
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
