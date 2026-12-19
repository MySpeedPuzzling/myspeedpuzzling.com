<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetHomeFeedRows;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPage;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPreferences;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\FeedChip;
use SpeedPuzzling\Web\Value\FeedCursor;
use SpeedPuzzling\Web\Value\FeedQuery;
use Symfony\Component\HttpFoundation\Request;

/**
 * What Home's feed template needs for its first render and for every page the controller appends - one place, so the
 * first render and the next pages read the same way
 */
readonly final class HomeFeedView
{
    public const string SEEN_SETTLED = 'done';

    public function __construct(
        private HomeFeedReader $reader,
        private FeedSettingsProvider $settingsProvider,
        private GetHomeFeedRows $getHomeFeedRows,
        private ClockInterface $clock,
        private FeedStatsRecorder $statsRecorder,
        private WidgetTapChip $widgetTapChip,
    ) {
    }

    /**
     * @return array{feed_page: FeedPage, feed_chip: FeedChip, feed_preferences: FeedPreferences, feed_since: null|array{followed: int, personal_bests: int, wishlist: int}, feed_nothing_new: bool, feed_seen_until: null|DateTimeImmutable}
     */
    public function firstPage(Request $request, null|PlayerProfile $viewer): array
    {
        $preferences = $this->settingsProvider->forViewer($viewer);
        // An explicit ?chip= wins for the visit (a tapped widget's only until the player picks a chip); else the chip the
        // player last picked (Jan 2026-12-09), else All
        $chip = $request->query->has('chip') && !$this->widgetTapChip->isOver($request)
            ? FeedChip::fromQuery($request->query->get('chip'))
            : ($preferences->lastChip ?? FeedChip::All);
        $seenUntil = $preferences->seenUntilAt;
        $page = $this->reader->page($viewer, $chip, null, $preferences, $seenUntil);

        // Nothing new: the calm line instead of the "Since" one (never both), and no count statement for it
        $nothingNew = $chip === FeedChip::All && $page->nothingNew;

        $this->statsRecorder->count($chip->value, 'chip_view');
        $this->statsRecorder->page($chip, $page, 1);

        if ($chip === FeedChip::All) {
            $this->statsRecorder->visit($viewer !== null, $seenUntil, $this->clock->now());
        }

        return [
            'feed_page' => $page,
            'feed_chip' => $chip,
            'feed_preferences' => $preferences,
            'feed_since' => $chip === FeedChip::All && $nothingNew === false ? $this->since($viewer, $preferences, $seenUntil) : null,
            'feed_nothing_new' => $nothingNew,
            'feed_seen_until' => $seenUntil,
        ];
    }

    /**
     * A next page: the chip, the cursor and the seen mark as the visit began (frozen, D20) come with the request
     */
    public function nextPage(Request $request, null|PlayerProfile $viewer): FeedPage
    {
        $chip = FeedChip::fromQuery($request->query->get('chip'));
        $preferences = $this->settingsProvider->forViewer($viewer);
        $cursor = FeedCursor::tryFromString($request->query->get('cursor'));
        $seen = $request->query->get('seen');
        // "done": a page before placed the caught-up marker or passed the mark (FeedPage::$markerSettled)
        $markerSettled = $seen === self::SEEN_SETTLED;
        $seenUntil = is_string($seen) && ctype_digit($seen) ? (new DateTimeImmutable('@' . $seen))->setTimezone(new DateTimeZone('UTC')) : null;

        $page = $this->reader->page($viewer, $chip, $cursor, $preferences, $seenUntil, $markerSettled);

        // A chip switch reads from the top (no cursor); a next page says how deep the reader is
        if ($cursor === null) {
            $this->statsRecorder->count($chip->value, 'chip_view');
        }

        $this->statsRecorder->page($chip, $page, $cursor === null ? 1 : self::pageNumber($request));

        return $page;
    }

    /**
     * The number of a next page (`?page=`, set by the page before - only for the feed's statistics)
     */
    public static function pageNumber(Request $request): int
    {
        $page = $request->query->get('page');

        return is_string($page) && ctype_digit($page) ? min(99, max(1, (int) $page)) : 1;
    }

    /**
     * "Since you were here": signed in, All chip, only when something counts
     *
     * @return null|array{followed: int, personal_bests: int, wishlist: int}
     */
    private function since(null|PlayerProfile $viewer, FeedPreferences $preferences, null|DateTimeImmutable $seenUntil): null|array
    {
        if ($viewer === null || $seenUntil === null) {
            return null;
        }

        $now = $this->clock->now();

        // Older than the log's useful window: the counts would be the whole month - the marker says enough
        if ($seenUntil < $now->modify('-7 days')) {
            return null;
        }

        $after = new FeedCursor($seenUntil, 'ffffffff-ffff-ffff-ffff-ffffffffffff');
        $base = static fn (FeedChip $chip): FeedQuery => new FeedQuery(
            viewerId: $viewer->playerId,
            viewerCountry: $viewer->country,
            followedIds: array_values($viewer->favoritePlayers),
            chip: $chip,
            preferences: $preferences,
            before: null,
            after: $after,
            notBefore: $seenUntil,
            limit: 1,
        );

        $counts = $this->getHomeFeedRows->sinceSummary($base(FeedChip::Following), $base(FeedChip::Market));

        return array_sum($counts) > 0 ? $counts : null;
    }
}
