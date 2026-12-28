<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

use SpeedPuzzling\Web\Value\FeedCursor;
use SpeedPuzzling\Web\Value\PuzzleCardLines;

/**
 * One page of Home's feed: its cards and where the next one starts (null = the end)
 */
readonly final class FeedPage
{
    /**
     * @param list<FeedCard> $cards
     * @param list<string> $replaces
     * @param array<string, PuzzleCardLines> $cardLines by puzzle id: how high the viewer's box on the puzzle's card is, of the
     *     puzzles they have a time on (FeedViewerSets)
     */
    public function __construct(
        public array $cards,
        public null|FeedCursor $nextCursor,
        // The top of a first page: the newest row's moment (the seen beacon) and a uuid7 made when the rows were read -
        // the "↑ N new" poll counts the rows written after it
        public null|FeedCursor $topCursor,
        // An earlier day more than a week back: the web shows "Show more" instead of loading by itself, so the footer
        // can be reached (HomeFeedReader::ENDLESS_EARLIER_DAYS; the apps are endless)
        public bool $showMore = false,
        // The caught-up marker is on this page or an earlier one, or can no longer come: the next page adds none
        public bool $markerSettled = false,
        // The first All page of a signed-in viewer seen within the day, and nothing in it came after their seen mark
        // except their own rows: "Nothing new since your last visit" instead of the "Since" line, and no marker
        public bool $nothingNew = false,
        // "↑ N new": card ids already on screen that a card of this block replaces (a followed player's session that
        // grew - the merged card goes on top, the old one leaves; docs/features/home-feed/ranking.md)
        public array $replaces = [],
        public array $cardLines = [],
    ) {
    }
}
