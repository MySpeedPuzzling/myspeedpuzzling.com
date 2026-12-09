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
     */
    public function page(null|PlayerProfile $viewer, FeedChip $chip, null|FeedCursor $cursor, FeedPreferences $preferences, null|DateTimeImmutable $seenUntil): FeedPage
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
            return $this->recentPage($viewer, $cursor, $preferences, $followedIds, $seenUntil, $now, $dayAgo);
        }

        return $this->earlierDayPage($viewer, $cursor, $preferences, $followedIds, $now);
    }

    /**
     * The rows newer than `$after` on the chip - "↑ N new"
     */
    public function newerCount(null|PlayerProfile $viewer, FeedChip $chip, FeedCursor $after, FeedPreferences $preferences): int
    {
        return $this->getHomeFeedRows->countNewer($this->query($viewer, $chip, $preferences, null, $after, $after->occurredAt, 1000));
    }

    /**
     * The cards of the rows newer than `$after`, put on top when the pill is tapped - the same reading as newerCount()
     */
    public function newerPage(null|PlayerProfile $viewer, FeedChip $chip, FeedCursor $after, FeedPreferences $preferences): FeedPage
    {
        $rows = $this->getHomeFeedRows->page($this->query($viewer, $chip, $preferences, null, $after, $after->occurredAt, self::SLICE_ROWS));
        $followedIds = $viewer !== null ? array_values(array_map('strtolower', $viewer->favoritePlayers)) : [];

        $cards = $chip === FeedChip::All
            ? $this->assembler->recent($rows, $viewer?->playerId, $followedIds, $preferences, false)['cards']
            : $this->assembler->plain($rows, $viewer?->playerId, $followedIds, $chip);

        return new FeedPage(cards: $cards, nextCursor: null, topCursor: self::cursorOf($rows[0] ?? null) ?? $after);
    }

    /**
     * @param list<string> $followedIds
     */
    private function recentPage(null|PlayerProfile $viewer, null|FeedCursor $cursor, FeedPreferences $preferences, array $followedIds, null|DateTimeImmutable $seenUntil, DateTimeImmutable $now, DateTimeImmutable $dayAgo): FeedPage
    {
        $rows = $this->getHomeFeedRows->page($this->query($viewer, FeedChip::All, $preferences, $cursor, null, $dayAgo, self::SLICE_ROWS));
        $sliceWasFull = count($rows) >= self::SLICE_ROWS;
        $assembled = $this->assembler->recent($rows, $viewer?->playerId, $followedIds, $preferences, $sliceWasFull);
        $cards = $assembled['cards'];
        $lastRow = $assembled['lastRow'];

        if ($cursor === null && $viewer !== null && $preferences->isOn(FeedCardKind::BeatYourTime)) {
            $cards = $this->withBeatCards($cards, $viewer, $preferences);
        }

        $seenWithinDay = $seenUntil !== null && $seenUntil > $dayAgo;

        if ($seenWithinDay) {
            $cards = $this->assembler->placeSeenMarker($cards, $seenUntil);
        }

        $reachedDayEdge = $lastRow === null || ($sliceWasFull === false && $lastRow === end($rows));

        if ($reachedDayEdge === false) {
            return new FeedPage(cards: $cards, nextCursor: self::cursorOf($lastRow), topCursor: $cursor === null ? self::cursorOf($rows[0] ?? null) : null);
        }

        // The feed crosses 24 hours here: the one marker, unless it already sits where the viewer left off (D-merge)
        $hasMarker = array_filter($cards, static fn (FeedCard $card): bool => $card->type === FeedCard::CAUGHT_UP) !== [];

        if ($hasMarker === false && ($seenWithinDay === false || $cards !== [])) {
            $cards[] = new FeedCard(type: FeedCard::CAUGHT_UP, domId: 'feed-caught-up', at: $dayAgo, extra: ['seen' => false]);
        }

        return new FeedPage(
            cards: $cards,
            nextCursor: new FeedCursor($dayAgo, self::LAST_ID),
            topCursor: $cursor === null ? (self::cursorOf($rows[0] ?? null) ?? new FeedCursor($now, self::LAST_ID)) : null,
        );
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
        $rows = $this->getHomeFeedRows->page($this->query($viewer, $chip, $preferences, $cursor, null, $now->modify("-{$days} days"), self::CHIP_PAGE_ROWS + 1));
        $more = count($rows) > self::CHIP_PAGE_ROWS;
        $rows = array_slice($rows, 0, self::CHIP_PAGE_ROWS);
        $cards = $this->assembler->plain($rows, $viewer?->playerId, $followedIds, $chip);

        if ($more === false) {
            $cards[] = new FeedCard(type: FeedCard::END, domId: 'feed-end', at: $now, extra: ['following' => $chip === FeedChip::Following, 'empty' => $cursor === null && $rows === []]);
        }

        return new FeedPage(
            cards: $cards,
            nextCursor: $more ? self::cursorOf(end($rows) ?: null) : null,
            topCursor: $cursor === null ? (self::cursorOf($rows[0] ?? null) ?? new FeedCursor($now, self::LAST_ID)) : null,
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
        $beaten = $this->getBeatYourTime->forViewer($viewer->playerId, $preferences->dismissedBeaten);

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
