<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

use SpeedPuzzling\Web\Value\FeedCursor;

/**
 * One page of Home's feed: its cards and where the next one starts (null = the end)
 */
readonly final class FeedPage
{
    /**
     * @param list<FeedCard> $cards
     */
    public function __construct(
        public array $cards,
        public null|FeedCursor $nextCursor,
        // The newest row of this page - the "↑ N new" poll counts what came after it
        public null|FeedCursor $topCursor,
        // The page is past the first 24 hours: the web shows "Show more" instead of loading by itself (D19)
        public bool $earlier = false,
    ) {
    }
}
