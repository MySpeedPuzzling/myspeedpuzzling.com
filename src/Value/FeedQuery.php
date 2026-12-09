<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPreferences;

/**
 * One read of Home's feed: who reads, which chip, what Customize says and where the slice starts
 */
readonly final class FeedQuery
{
    /**
     * @param list<string> $followedIds the viewer's favorite players (from the profile, no query)
     * @param list<string> $ids
     */
    public function __construct(
        public null|string $viewerId,
        public null|string $viewerCountry,
        public array $followedIds,
        public FeedChip $chip,
        public FeedPreferences $preferences,
        // Rows strictly older than this (keyset); null = from now
        public null|FeedCursor $before,
        // Rows strictly newer than this ("↑ N new"); null = no lower keyset
        public null|FeedCursor $after,
        // Never older than this (the 24 h window, a day, the 30-day scan bound of filtered chips, the 90-day log)
        public DateTimeImmutable $notBefore,
        public int $limit,
        // Earlier days: only what can become a highlight - weight ≥ 2, a photo, a listing or round, own or followed
        public bool $highlightsOnly = false,
        // Rows written after this feed_event id ("↑ N new"): ids are uuid7 made at write, so a row the async worker
        // writes late with an older moment still counts as new
        public null|string $writtenAfterId = null,
        // Rows written up to this feed_event id (a page mark, uuid7): every page of one reading plans the same rows, and
        // a row written later is only ever in "↑ N new" (docs/features/home-feed/ranking.md)
        public null|string $upToId = null,
        // Only these feed_event ids (a group card's rows, opened later - hub_feed_group): a filter on top of every
        // other condition, never a way around one
        public array $ids = [],
    ) {
    }
}
