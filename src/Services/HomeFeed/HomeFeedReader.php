<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetBeatYourTime;
use SpeedPuzzling\Web\Query\GetHomeFeedRows;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPage;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPreferences;
use SpeedPuzzling\Web\Results\HomeFeed\FeedRow;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\FeedCardKind;
use SpeedPuzzling\Web\Value\FeedChip;
use SpeedPuzzling\Web\Value\FeedCursor;
use SpeedPuzzling\Web\Value\FeedQuery;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;

/**
 * Reads one page of Home's feed (docs/features/home-feed/phase-2-feed.md "Read model"): the rows of the slice
 * (GetHomeFeedRows), "Someone was faster than you" on the first All page, the assembler, the single caught-up marker
 * and where the next page starts.
 *
 * The All chip reads the last 24 hours in slices of whole hours (≤ 400 rows, ≤ ~25 cards), then one earlier day per page
 * as highlights; every other chip reads 25 rows a page, at most 30 days back (Following) or the whole 90-day log.
 */
readonly final class HomeFeedReader
{
    public const int RECENT_HOURS = 24;
    public const int SLICE_ROWS = 400;
    public const int CHIP_PAGE_ROWS = 25;
    public const int FILTERED_SCAN_DAYS = 30;
    public const int LOG_DAYS = 90;
    private const int MAX_EMPTY_DAYS_SKIPPED = 6;
    private const int BEAT_CARDS = 3;
    // The pill counts up to this many and then says "99+"
    public const int NEW_COUNT_CAP = 100;
    private const string LAST_ID = 'ffffffff-ffff-ffff-ffff-ffffffffffff';

    public function __construct(
        private GetHomeFeedRows $getHomeFeedRows,
        private GetBeatYourTime $getBeatYourTime,
        private FeedAssembler $assembler,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param null|DateTimeImmutable $seenUntil the viewer's seen mark as it was when the visit began (frozen, D20)
     * @param bool $markerSettled a page before placed the caught-up marker or passed the mark (FeedPage::$markerSettled)
     */
    public function page(null|PlayerProfile $viewer, FeedChip $chip, null|FeedCursor $cursor, FeedPreferences $preferences, null|DateTimeImmutable $seenUntil, bool $markerSettled = false): FeedPage
    {
        $now = $this->clock->now();
        $followedIds = $viewer !== null ? array_values(array_map('strtolower', $viewer->favoritePlayers)) : [];

        if ($chip === FeedChip::Following && ($viewer === null || $followedIds === [])) {
            return new FeedPage(
                cards: [new FeedCard(type: $viewer === null ? FeedCard::GUEST_FOLLOWING : FeedCard::NO_FOLLOWS, domId: 'feed-following-empty', at: $now)],
                nextCursor: null,
                topCursor: null,
            );
        }

        if ($chip !== FeedChip::All) {
            return $this->chipPage($viewer, $chip, $cursor, $preferences, $followedIds, $now);
        }

        $dayAgo = $now->modify('-' . self::RECENT_HOURS . ' hours');

        if ($cursor === null || $cursor->occurredAt > $dayAgo) {
            return $this->recentPage($viewer, $cursor, $preferences, $followedIds, $seenUntil, $now, $dayAgo, $markerSettled);
        }

        return $this->earlierDayPage($viewer, $cursor, $preferences, $followedIds, $now);
    }

    /**
     * The rows newer than `$after` on the chip - "↑ N new"
     */
    public function newerCount(null|PlayerProfile $viewer, FeedChip $chip, FeedCursor $after, FeedPreferences $preferences): int
    {
        return $this->getHomeFeedRows->countNewer($this->newerQuery($viewer, $chip, $preferences, $after, self::NEW_COUNT_CAP));
    }

    /**
     * The cards of the rows newer than `$after`, put on top when the pill is tapped - the same reading as newerCount()
     */
    public function newerPage(null|PlayerProfile $viewer, FeedChip $chip, FeedCursor $after, FeedPreferences $preferences): FeedPage
    {
        $read = $this->getHomeFeedRows->pageRead($this->newerQuery($viewer, $chip, $preferences, $after, self::SLICE_ROWS));
        $rows = $read['rows'];
        $followedIds = $viewer !== null ? array_values(array_map('strtolower', $viewer->favoritePlayers)) : [];

        $cards = $chip === FeedChip::All
            ? $this->assembler->recent($rows, $viewer?->playerId, $followedIds, $preferences, false)['cards']
            : $this->assembler->plain($rows, $viewer?->playerId, $followedIds, $chip);

        return new FeedPage(cards: $cards, nextCursor: null, topCursor: self::topCursor($rows[0] ?? null, $this->clock->now(), $read['readMark']));
    }

    /**
     * @param list<string> $followedIds
     */
    private function recentPage(null|PlayerProfile $viewer, null|FeedCursor $cursor, FeedPreferences $preferences, array $followedIds, null|DateTimeImmutable $seenUntil, DateTimeImmutable $now, DateTimeImmutable $dayAgo, bool $markerSettled): FeedPage
    {
        $read = $this->getHomeFeedRows->pageRead($this->query($viewer, FeedChip::All, $preferences, $cursor, null, $dayAgo, self::SLICE_ROWS));
        $rows = $read['rows'];
        $sliceWasFull = count($rows) >= self::SLICE_ROWS;
        $assembled = $this->assembler->recent($rows, $viewer?->playerId, $followedIds, $preferences, $sliceWasFull);
        $cards = $assembled['cards'];
        $lastRow = $assembled['lastRow'];
        $reachedDayEdge = $lastRow === null || ($sliceWasFull === false && $lastRow === end($rows));

        // The one caught-up marker (D-merge), before the beat cards join (they are no rows of the slice). A viewer seen
        // within the day has it where they left off, on whichever page that falls; else (or when every row of the day
        // was newer than the mark) it closes the day where the feed crosses 24 hours. Once settled, never again.
        $seenWithinDay = $seenUntil !== null && $seenUntil > $dayAgo;

        // Nothing came after the seen mark (the viewer's own rows aside - they know them): the page opens with "Nothing
        // new since your last visit" and has no marker at all - not under the viewer's own new card, and not under
        // cards a later "↑ N new" puts on top (the controller then reads with seen=done)
        $nothingNew = $cursor === null && $viewer !== null && $seenWithinDay
            && self::hasRowsAfter($rows, $seenUntil, $viewer->playerId) === false;

        if ($nothingNew) {
            $markerSettled = true;
        }

        if ($markerSettled === false && $seenWithinDay) {
            $placed = $this->assembler->placeSeenMarker($cards, $seenUntil, $cursor === null);
            $cards = $placed['cards'];
            $markerSettled = $placed['settled'];
        }

        if ($markerSettled === false && $reachedDayEdge) {
            if ($seenWithinDay === false) {
                $cards[] = new FeedCard(type: FeedCard::CAUGHT_UP, domId: 'feed-caught-up', at: $dayAgo, extra: ['seen' => false]);
            } elseif ($cards !== [] || $cursor !== null) {
                $cards[] = new FeedCard(type: FeedCard::CAUGHT_UP, domId: 'feed-caught-up', at: $seenUntil, extra: ['seen' => true]);
            }

            $markerSettled = true;
        }

        if ($cursor === null && $viewer !== null && $preferences->isOn(FeedCardKind::BeatYourTime)) {
            $cards = $this->withBeatCards($cards, $viewer, $preferences);
        }

        $topCursor = $cursor === null ? self::topCursor($rows[0] ?? null, $now, $read['readMark']) : null;

        if ($reachedDayEdge === false) {
            return new FeedPage(cards: $cards, nextCursor: self::cursorOf($lastRow), topCursor: $topCursor, markerSettled: $markerSettled, nothingNew: $nothingNew);
        }

        return new FeedPage(
            cards: $cards,
            nextCursor: new FeedCursor($dayAgo, self::LAST_ID),
            topCursor: $topCursor,
            markerSettled: $markerSettled,
            nothingNew: $nothingNew,
        );
    }

    /**
     * Whether a row of the slice (newest first) came after the seen mark and is somebody else's - the viewer's own
     * finish logged since is no news to them
     *
     * @param list<FeedRow> $rows
     */
    private static function hasRowsAfter(array $rows, DateTimeImmutable $seenUntil, string $viewerId): bool
    {
        foreach ($rows as $row) {
            if ($row->occurredAt <= $seenUntil) {
                return false;
            }

            if ($row->involves($viewerId) === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $followedIds
     */
    private function earlierDayPage(null|PlayerProfile $viewer, FeedCursor $cursor, FeedPreferences $preferences, array $followedIds, DateTimeImmutable $now): FeedPage
    {
        $zone = self::zoneOf($viewer);
        $logStart = $now->modify('-' . self::LOG_DAYS . ' days');
        $before = $cursor;

        for ($skipped = 0; $skipped <= self::MAX_EMPTY_DAYS_SKIPPED; $skipped++) {
            $day = FeedAssembler::localDay($before->occurredAt->modify('-1 second'), $zone);
            $dayStart = $day->setTimezone(new DateTimeZone('UTC'));

            if ($before->occurredAt <= $logStart) {
                break;
            }

            $notBefore = $dayStart < $logStart ? $logStart : $dayStart;
            $rows = $this->getHomeFeedRows->page($this->query($viewer, FeedChip::All, $preferences, $before, null, $notBefore, self::SLICE_ROWS, highlightsOnly: true));
            $cards = $this->assembler->earlierDay($day, $rows, $viewer?->playerId, $followedIds, $preferences);
            $next = new FeedCursor($notBefore, self::LAST_ID);

            if ($cards !== []) {
                return new FeedPage(cards: $cards, nextCursor: $notBefore > $logStart ? $next : null, topCursor: null, earlier: true);
            }

            $before = $next;
        }

        if ($before->occurredAt > $logStart) {
            // A long quiet stretch: the next page goes on from there
            return new FeedPage(cards: [], nextCursor: $before, topCursor: null, earlier: true);
        }

        return new FeedPage(
            cards: [new FeedCard(type: FeedCard::END, domId: 'feed-end', at: $logStart, extra: ['following' => false])],
            nextCursor: null,
            topCursor: null,
            earlier: true,
        );
    }

    /**
     * @param list<string> $followedIds
     */
    private function chipPage(null|PlayerProfile $viewer, FeedChip $chip, null|FeedCursor $cursor, FeedPreferences $preferences, array $followedIds, DateTimeImmutable $now): FeedPage
    {
        $days = $chip === FeedChip::Following ? self::FILTERED_SCAN_DAYS : self::LOG_DAYS;
        $read = $this->getHomeFeedRows->pageRead($this->query($viewer, $chip, $preferences, $cursor, null, $now->modify("-{$days} days"), self::CHIP_PAGE_ROWS + 1));
        $rows = $read['rows'];
        $more = count($rows) > self::CHIP_PAGE_ROWS;
        $rows = array_slice($rows, 0, self::CHIP_PAGE_ROWS);
        $cards = $this->assembler->plain($rows, $viewer?->playerId, $followedIds, $chip);

        if ($more === false) {
            $cards[] = new FeedCard(type: FeedCard::END, domId: 'feed-end', at: $now, extra: ['following' => $chip === FeedChip::Following, 'empty' => $cursor === null && $rows === []]);
        }

        return new FeedPage(
            cards: $cards,
            nextCursor: $more ? self::cursorOf(end($rows) ?: null) : null,
            topCursor: $cursor === null ? self::topCursor($rows[0] ?? null, $now, $read['readMark']) : null,
        );
    }

    /**
     * "Someone was faster than you": at most 3 cards, then one "N more people were faster than you this week"
     *
     * @param list<FeedCard> $cards
     * @return list<FeedCard>
     */
    private function withBeatCards(array $cards, PlayerProfile $viewer, FeedPreferences $preferences): array
    {
        $beaten = $this->getBeatYourTime->forViewer($viewer->playerId, $preferences->dismissedBeaten, $preferences->hiddenPlayerIds);

        if ($beaten === []) {
            return $cards;
        }

        $extra = [];

        foreach (array_slice($beaten, 0, self::BEAT_CARDS) as $beat) {
            $extra[] = new FeedCard(type: FeedCard::BEAT, domId: 'feed-beat-' . $beat->feedEventId, at: $beat->occurredAt, beat: $beat);
        }

        $rest = count($beaten) - self::BEAT_CARDS;

        if ($rest > 0) {
            $extra[] = new FeedCard(type: FeedCard::BEAT_MORE, domId: 'feed-beat-more', at: $beaten[self::BEAT_CARDS]->occurredAt, extra: ['count' => $rest]);
        }

        // Each at its moment; one older than the page goes last
        foreach ($extra as $card) {
            $position = count($cards);

            foreach ($cards as $index => $existing) {
                if ($existing->at <= $card->at) {
                    $position = $index;

                    break;
                }
            }

            array_splice($cards, $position, 0, [$card]);
        }

        return $cards;
    }

    private function query(null|PlayerProfile $viewer, FeedChip $chip, FeedPreferences $preferences, null|FeedCursor $before, null|FeedCursor $after, DateTimeImmutable $notBefore, int $limit, bool $highlightsOnly = false): FeedQuery
    {
        return new FeedQuery(
            viewerId: $viewer?->playerId,
            viewerCountry: $viewer?->country,
            followedIds: $viewer !== null ? array_values($viewer->favoritePlayers) : [],
            chip: $chip,
            preferences: $preferences,
            before: $before,
            after: $after,
            notBefore: $notBefore,
            limit: $limit,
            highlightsOnly: $highlightsOnly,
        );
    }

    /**
     * "↑ N new": the rows written after the top cursor's id (made when the list was read), within the last 24 hours -
     * a cursor from long ago (a stale tab, a made-up one) never counts the whole log on every poll
     */
    private function newerQuery(null|PlayerProfile $viewer, FeedChip $chip, FeedPreferences $preferences, FeedCursor $after, int $limit): FeedQuery
    {
        $query = $this->query($viewer, $chip, $preferences, null, null, $this->clock->now()->modify('-' . self::RECENT_HOURS . ' hours'), $limit);

        return new FeedQuery(
            viewerId: $query->viewerId,
            viewerCountry: $query->viewerCountry,
            followedIds: $query->followedIds,
            chip: $query->chip,
            preferences: $query->preferences,
            before: null,
            after: null,
            notBefore: $query->notBefore,
            limit: $limit,
            writtenAfterId: $after->id,
        );
    }

    /**
     * The top of a freshly read list: the newest row's moment (the seen beacon marks up to it) and the read mark - a
     * uuid7 made just before the rows were read (GetHomeFeedRows::pageRead(), kept with a guest's cached rows), so
     * "↑ N new" counts exactly the rows written after them
     */
    private static function topCursor(null|FeedRow $first, DateTimeImmutable $now, string $readMark): FeedCursor
    {
        return new FeedCursor($first->occurredAt ?? $now, $readMark);
    }

    private static function cursorOf(null|FeedRow $row): null|FeedCursor
    {
        return $row === null ? null : new FeedCursor($row->occurredAt, $row->id);
    }

    /**
     * The viewer's days (D9): their time zone, else their country's main zone, else UTC; guests UTC
     */
    public static function zoneOf(null|PlayerProfile $viewer): DateTimeZone
    {
        if ($viewer?->timezone !== null && TimezoneIdentifier::isListed($viewer->timezone)) {
            return new DateTimeZone($viewer->timezone);
        }

        if ($viewer?->country !== null && strlen($viewer->country) === 2) {
            $zones = DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, strtoupper($viewer->country));

            if ($zones !== []) {
                return new DateTimeZone($zones[0]);
            }
        }

        return new DateTimeZone('UTC');
    }
}
