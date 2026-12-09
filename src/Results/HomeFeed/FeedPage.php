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
        // The top of a first page: the newest row's moment (the seen beacon) and a uuid7 made when the rows were read -
        // the "↑ N new" poll counts the rows written after it
        public null|FeedCursor $topCursor,
        // The page is past the first 24 hours: the web shows "Show more" instead of loading by itself (D19)
        public bool $earlier = false,
        // The caught-up marker is on this page or an earlier one, or can no longer come: the next page adds none
        public bool $markerSettled = false,
        // The first All page of a signed-in viewer seen within the day, and nothing in it came after their seen mark
        // except their own rows: "Nothing new since your last visit" instead of the "Since" line, and no marker
        public bool $nothingNew = false,
    ) {
    }
}
