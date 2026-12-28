<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetBeatYourTime;
use SpeedPuzzling\Web\Query\GetQuestionsForYou;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Query\GetFeedViewerSets;
use SpeedPuzzling\Web\Query\GetHomeFeedRows;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCandidate;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPage;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPlanContext;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPlannedCard;
use SpeedPuzzling\Web\Results\HomeFeed\FeedViewerSets;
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
 * The All chip shows its last 24 hours most recent first (docs/features/home-feed/ranking.md): the window's narrow rows
 * (GetHomeFeedRows::candidates()) grouped by FeedPlanner (a player's session, one puzzle's finishes - PHP only), then
 * the page's rows in full for its cards (GetHomeFeedRows::pageRead()). A page is a keyset over the cards (25, ≤ 150
 * rows); its cursor keeps the last card's moment and first row id and the page mark, so every page groups the same
 * rows - no card twice, none skipped. Earlier days (Jan 2026-12-09) the same way: each local day complete, newest first,
 * grouped by the same planner, paged by the same keyset under the same mark, a header on top of each. Every other chip
 * reads 25 rows a page, at most 30 days back (Following) or the whole 90-day log.
 */
readonly final class HomeFeedReader
{
    public const int RECENT_HOURS = 24;
    public const int SLICE_ROWS = 400;
    public const int CHIP_PAGE_ROWS = 25;
    public const int FILTERED_SCAN_DAYS = 30;
    public const int LOG_DAYS = 90;
    // Days read in one earlier-day request before an empty page hands on (each empty one is followed by one probe)
    private const int MAX_DAYS_A_PAGE = 3;
    // The web loads earlier days by itself this many days back, then waits for "Show more" so the footer can be reached
    // (replaces D19's "Show more" after 24 h - Jan 2026-12-09, an endless feed); the apps are endless to the log's end
    public const int ENDLESS_EARLIER_DAYS = 7;
    private const int BEAT_CARDS = 3;
    // The pill counts up to this many and then says "99+"
    public const int NEW_COUNT_CAP = 100;
    private const string LAST_ID = 'ffffffff-ffff-ffff-ffff-ffffffffffff';
    private const string FIRST_ID = '00000000-0000-0000-0000-000000000000';
    // The busiest 24 hours held 1,830 rows - the window is read whole
    private const int WINDOW_ROWS = 5000;

    public function __construct(
        private GetHomeFeedRows $getHomeFeedRows,
        private GetBeatYourTime $getBeatYourTime,
        private FeedAssembler $assembler,
        private FeedPlanner $planner,
        private GetFeedViewerSets $getFeedViewerSets,
        private ClockInterface $clock,
        private GetQuestionsForYou $getQuestionsForYou,
        private PuzzleQaFeature $puzzleQaFeature,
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

        if ($cursor !== null && $this->isEarlierDay($cursor, $now)) {
            return $this->earlierDayPage($viewer, $cursor, $preferences, $followedIds, $now);
        }

        return $this->recentPage($viewer, $cursor, $preferences, $followedIds, $seenUntil, $now, $markerSettled);
    }

    /**
     * Is the cursor past the 24 hours: an earlier day's start (the edge where the day above ended, LAST_ID) or a card of
     * one (under the window's edge of its mark). A cursor without a mark is a tab from before: past 24 hours an earlier
     * day, else planned again from a fresh mark, under its moment.
     */
    private function isEarlierDay(FeedCursor $cursor, DateTimeImmutable $now): bool
    {
        if ($cursor->pageMark === null) {
            return $cursor->occurredAt <= $now->modify('-' . self::RECENT_HOURS . ' hours');
        }

        return $cursor->id === self::LAST_ID || $cursor->occurredAt < $this->windowEdge($this->pageMark($cursor, $now));
    }

    /**
     * The rows newer than `$after` on the chip - "↑ N new"
     */
    public function newerCount(null|PlayerProfile $viewer, FeedChip $chip, FeedCursor $after, FeedPreferences $preferences): int
    {
        return $this->getHomeFeedRows->countNewer($this->newerQuery($viewer, $chip, $preferences, $after, self::NEW_COUNT_CAP));
    }

    /**
     * The cards of the rows newer than `$after`, put on top when the pill is tapped - the same reading as newerCount().
     * The All chip groups only those rows, as a block of their own put on top: the list below never changes (Jan's
     * rule) and every counted row is in it exactly once.
     */
    public function newerPage(null|PlayerProfile $viewer, FeedChip $chip, FeedCursor $after, FeedPreferences $preferences): FeedPage
    {
        $followedIds = $viewer !== null ? array_values(array_map('strtolower', $viewer->favoritePlayers)) : [];
        $now = $this->clock->now();

        if ($chip !== FeedChip::All) {
            $read = $this->getHomeFeedRows->pageRead($this->newerQuery($viewer, $chip, $preferences, $after, self::SLICE_ROWS), shareable: false);
            $sets = $this->chipSets($viewer, $chip);
            $cards = $this->assembler->plain($read['rows'], $viewer?->playerId, $followedIds, $chip, $preferences, $sets);

            return new FeedPage(cards: $cards, nextCursor: null, topCursor: self::topCursor($read['rows'][0] ?? null, $now, $read['readMark']), cardLines: $sets->cardLines);
        }

        $mark = Uuid::uuid7()->toString();
        $query = self::withMark($this->newerQuery($viewer, $chip, $preferences, $after, self::WINDOW_ROWS), $mark);
        $candidates = $this->getHomeFeedRows->candidates($query, firstPage: false)['rows'];
        $context = $this->planContext($viewer, $preferences, $followedIds);
        $planned = $this->planner->plan($candidates, $context)->cards;
        $merged = $this->mergeGrownSessions($planned, $candidates, $viewer, $preferences, $after, $mark, $context);
        $cards = [...$merged['cards'], ...$this->hydrate($merged['planned'], $query, null, $context)];

        // Ids the merged cards replace, so the controller can take the old ones off the list
        return new FeedPage(cards: $cards, nextCursor: null, topCursor: self::topCursor($candidates[0] ?? null, $now, $mark), replaces: $merged['replaces'], cardLines: $context->sets->cardLines);
    }

    /**
     * A group card's rows, opened (hub_feed_group): the given ids read again through every condition of the All chip
     * (blocks, privacy, verification, mutes - live), within the log, in the card's order. A row gone or hidden since the
     * card was shown is left out; an id the viewer may not see brings nothing.
     *
     * @param list<string> $ids
     * @return list<FeedRow>
     */
    public function groupRows(null|PlayerProfile $viewer, FeedPreferences $preferences, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $query = $this->query($viewer, FeedChip::All, $preferences, null, null, $this->clock->now()->modify('-' . self::LOG_DAYS . ' days'), count($ids));
        $query = new FeedQuery(
            viewerId: $query->viewerId,
            viewerCountry: $query->viewerCountry,
            followedIds: $query->followedIds,
            chip: $query->chip,
            preferences: $query->preferences,
            before: null,
            after: null,
            notBefore: $query->notBefore,
            limit: $query->limit,
            ids: $ids,
        );
        $rows = [];

        foreach ($this->getHomeFeedRows->pageRead($query, shareable: false)['rows'] as $row) {
            $rows[$row->id] = $row;
        }

        $ordered = [];

        foreach ($ids as $id) {
            if (isset($rows[$id])) {
                $ordered[] = $rows[$id];
            }
        }

        return $ordered;
    }

    /**
     * A player still puzzling: their new finishes continue a session already on screen. The session becomes one busy
     * card with the rows on screen and the new ones - on top, like every new card - and the cards it replaces leave the
     * list (FeedPage::$replaces): never the same finish twice. A session of fewer than 3 stays as it was (the new card on
     * top, the old one in its place).
     *
     * @param list<FeedPlannedCard> $planned the new block
     * @param list<FeedCandidate> $newRows
     * @return array{planned: list<FeedPlannedCard>, cards: list<FeedCard>, replaces: list<string>}
     */
    private function mergeGrownSessions(array $planned, array $newRows, null|PlayerProfile $viewer, FeedPreferences $preferences, FeedCursor $after, string $mark, FeedPlanContext $context): array
    {
        $personal = array_filter($planned, static fn (FeedPlannedCard $card): bool => in_array($card->type, [FeedCard::FINISH, FeedCard::BUSY], true) && $card->actorId !== null);

        if ($personal === [] || $viewer === null) {
            return ['planned' => $planned, 'cards' => [], 'replaces' => []];
        }

        // The list's window as it was read (rows up to the top mark)
        $listQuery = self::withMark($this->query($viewer, FeedChip::All, $preferences, null, null, $this->clock->now()->modify('-' . self::RECENT_HOURS . ' hours'), self::WINDOW_ROWS), $after->id);
        $listRows = $this->getHomeFeedRows->candidates($listQuery, firstPage: false)['rows'];
        $sessions = [];
        $replaces = [];
        $mergedIds = [];

        foreach ($personal as $card) {
            if (isset($sessions[(string) $card->actorId])) {
                continue;
            }

            $mine = static fn (FeedCandidate $row): bool => $row->isFinish() && $row->actorId === $card->actorId && $row->actorMasked === false;
            $fresh = array_values(array_filter($newRows, $mine));
            $old = array_values(array_filter($listRows, $mine));

            if ($fresh === [] || $old === []) {
                continue;
            }

            // The old rows that the session reaches back to: gaps under 45 minutes from the oldest new finish down
            $joined = [];
            $edge = $fresh[count($fresh) - 1]->occurredAt->getTimestamp();

            foreach ($old as $row) {
                if ($edge - $row->occurredAt->getTimestamp() >= FeedPlanner::SESSION_GAP_SECONDS) {
                    break;
                }

                $joined[] = $row;
                $edge = $row->occurredAt->getTimestamp();
            }

            if ($joined === [] || count($fresh) + count($joined) < FeedPlanner::BUSY_MIN_FINISHES) {
                continue;
            }

            $sessions[(string) $card->actorId] = ['reason' => in_array($card->reason, [FeedCard::REASON_OWN, FeedCard::REASON_FOLLOWED], true) ? $card->reason : '', 'fresh' => $fresh, 'old' => $joined];

            foreach ($fresh as $row) {
                $mergedIds[$row->id] = true;
            }

            foreach ($joined as $row) {
                $replaces[] = 'feed-card-' . $row->id;
                $replaces[] = 'feed-busy-' . $row->id;
            }
        }

        if ($sessions === []) {
            return ['planned' => $planned, 'cards' => [], 'replaces' => []];
        }

        // The new block without the rows the merged cards hold (a busy card of new rows only goes whole)
        $planned = array_values(array_filter($planned, static fn (FeedPlannedCard $card): bool => array_intersect_key(array_flip($card->rowIds), $mergedIds) === []));

        // The merged sessions' rows in full, the list's and the new ones (one statement)
        $oldest = min(array_map(static fn (array $session): int => $session['old'][count($session['old']) - 1]->occurredAt->getTimestamp(), $sessions));
        $range = new FeedQuery(
            viewerId: $viewer->playerId,
            viewerCountry: $viewer->country,
            followedIds: array_values($viewer->favoritePlayers),
            chip: FeedChip::All,
            preferences: $preferences,
            before: null,
            after: null,
            notBefore: (new DateTimeImmutable('@' . $oldest))->setTimezone(new DateTimeZone('UTC')),
            limit: self::WINDOW_ROWS,
            upToId: $mark,
        );
        $rows = [];

        foreach ($this->getHomeFeedRows->pageRead($range, shareable: false)['rows'] as $row) {
            $rows[$row->id] = $row;
        }

        $cards = [];

        foreach ($sessions as $session) {
            $sessionRows = [];

            foreach ([...$session['fresh'], ...$session['old']] as $candidate) {
                if (isset($rows[$candidate->id])) {
                    $sessionRows[] = $rows[$candidate->id];
                }
            }

            if ($sessionRows === [] || $sessionRows[0]->actor === null || $sessionRows[0]->actor->isPrivate) {
                continue;
            }

            $cards[] = new FeedCard(
                type: FeedCard::BUSY,
                domId: 'feed-busy-' . $sessionRows[0]->id,
                at: $sessionRows[0]->occurredAt,
                rows: $sessionRows,
                reason: $session['reason'],
                extra: FeedAssembler::viewerSecondsOfSession($sessionRows, $context->viewerId, $context->sets),
            );
        }

        return ['planned' => $planned, 'cards' => $cards, 'replaces' => $replaces];
    }

    /**
     * The All chip's 24 hours, planned: the window anchored at the page mark (the first page makes it, the next pages
     * carry it), whole 2-hour blocks from the cursor's edge until about 25 cards
     *
     * @param list<string> $followedIds
     */
    private function recentPage(null|PlayerProfile $viewer, null|FeedCursor $cursor, FeedPreferences $preferences, array $followedIds, null|DateTimeImmutable $seenUntil, DateTimeImmutable $now, bool $markerSettled): FeedPage
    {
        $mark = $this->pageMark($cursor, $now);
        $read = $this->getHomeFeedRows->candidates($this->windowQuery($viewer, $preferences, $mark), firstPage: $cursor === null);
        $candidates = $read['rows'];
        // A guest's first page may come from the everyone layer, read a few seconds before with its own mark
        $mark = $read['readMark'];
        $query = $this->windowQuery($viewer, $preferences, $mark);
        $windowStart = $query->notBefore;

        $seenWithinDay = $seenUntil !== null && $seenUntil > $windowStart;
        $context = $this->planContext($viewer, $preferences, $followedIds);
        // The cursor: the last card's moment and first row id (a cursor without a mark, from before: under its moment)
        $afterId = $cursor !== null ? ($cursor->pageMark !== null ? $cursor->id : self::FIRST_ID) : null;
        $page = $this->planner->plan($candidates, $context)->page($cursor?->occurredAt, $afterId, FeedAssembler::CARDS_PER_PAGE);
        $cards = $this->hydrate($page['cards'], $query, $cursor?->occurredAt, $context);
        $reachedDayEdge = $page['more'] === false;

        // Nothing came after the seen mark (the viewer's own rows aside - they know them): the page opens with "Nothing
        // new since your last visit" and has no marker at all - not under the viewer's own new card, and not under
        // cards a later "↑ N new" puts on top (the controller then reads with seen=done)
        $nothingNew = $cursor === null && $viewer !== null && $seenWithinDay
            && self::hasRowsAfter($candidates, $seenUntil, $viewer->playerId) === false;

        if ($nothingNew) {
            $markerSettled = true;
        }

        // The one caught-up marker (D-merge), before the beat cards join (they are no rows of the window): before the first
        // card at or under the seen mark, on whichever page that falls; else (or when every row of the day was newer than
        // the mark) it closes the day where the feed crosses 24 hours. Once settled, never again
        if ($markerSettled === false && $seenWithinDay) {
            $placed = $this->assembler->placeSeenMarker($cards, $seenUntil, $cursor === null);
            $cards = $placed['cards'];
            $markerSettled = $placed['settled'];
        }

        if ($markerSettled === false && $reachedDayEdge) {
            if ($seenWithinDay === false) {
                $cards[] = new FeedCard(type: FeedCard::CAUGHT_UP, domId: 'feed-caught-up', at: $windowStart, extra: ['seen' => false]);
            } elseif ($cards !== [] || $cursor !== null) {
                $cards[] = new FeedCard(type: FeedCard::CAUGHT_UP, domId: 'feed-caught-up', at: $seenUntil, extra: ['seen' => true]);
            }

            $markerSettled = true;
        }

        if ($cursor === null && $viewer !== null && $preferences->isOn(FeedCardKind::BeatYourTime)) {
            $cards = $this->withBeatCards($cards, $viewer, $preferences);
        }

        if ($cursor === null && $viewer !== null) {
            $cards = $this->withQuestionCards($cards, $viewer, $preferences);
        }

        return new FeedPage(
            cards: $cards,
            // The next page starts under this page's last card, with the same mark; after the window, the earlier days
            nextCursor: $reachedDayEdge || $page['last'] === null
                ? new FeedCursor($windowStart, self::LAST_ID, $mark)
                : new FeedCursor($page['last']->at, $page['last']->firstRowId(), $mark),
            topCursor: $cursor === null ? self::topCursor($candidates[0] ?? null, $now, $mark) : null,
            markerSettled: $markerSettled,
            nothingNew: $nothingNew,
            cardLines: $context->sets->cardLines,
        );
    }

    /**
     * The All chip's window of one reading: the 24 hours up to the page mark's moment (or the clock's, if earlier -
     * the mark is made from the system time, the clock may be frozen in tests), rows written up to the mark
     */
    private function windowQuery(null|PlayerProfile $viewer, FeedPreferences $preferences, string $mark): FeedQuery
    {
        $query = $this->query($viewer, FeedChip::All, $preferences, null, null, $this->windowEdge($mark), self::WINDOW_ROWS);

        return self::withMark($query, $mark);
    }

    /**
     * Where a reading's 24 hours start, in whole seconds (as the statement compares): rows at or after it are the
     * window's, rows before it the earlier days' - every row in exactly one of them
     */
    private function windowEdge(string $mark): DateTimeImmutable
    {
        $start = min(self::momentOf($mark), $this->clock->now())->modify('-' . self::RECENT_HOURS . ' hours');

        return new DateTimeImmutable($start->format('Y-m-d H:i:s'), new DateTimeZone('UTC'));
    }

    /**
     * The page mark of a reading: the cursor's (a next page), else a new uuid7 made now - just before the window is
     * read. A mark that is no uuid7 or older than a week (a made-up or stale cursor) gives a fresh one; one from the
     * future anchors at the clock (windowQuery()).
     */
    private function pageMark(null|FeedCursor $cursor, DateTimeImmutable $now): string
    {
        $mark = $cursor?->pageMark;

        if ($mark !== null && $mark[14] === '7' && self::momentOf($mark) >= $now->modify('-7 days')) {
            return $mark;
        }

        return Uuid::uuid7()->toString();
    }

    /**
     * The moment a uuid7 was made (its first 48 bits: unix milliseconds)
     */
    private static function momentOf(string $uuid7): DateTimeImmutable
    {
        $milliseconds = (int) hexdec(substr(str_replace('-', '', $uuid7), 0, 12));

        return (new DateTimeImmutable('@' . intdiv($milliseconds, 1000)))->setTimezone(new DateTimeZone('UTC'));
    }

    private static function withMark(FeedQuery $query, string $mark): FeedQuery
    {
        return new FeedQuery(
            viewerId: $query->viewerId,
            viewerCountry: $query->viewerCountry,
            followedIds: $query->followedIds,
            chip: $query->chip,
            preferences: $query->preferences,
            before: $query->before,
            after: $query->after,
            notBefore: $query->notBefore,
            limit: $query->limit,
            writtenAfterId: $query->writtenAfterId,
            upToId: $mark,
        );
    }

    /**
     * @param list<string> $followedIds
     */
    private function planContext(null|PlayerProfile $viewer, FeedPreferences $preferences, array $followedIds): FeedPlanContext
    {
        return new FeedPlanContext(
            viewerId: $viewer !== null ? strtolower($viewer->playerId) : null,
            followedIds: array_fill_keys($followedIds, true),
            sets: $viewer !== null ? $this->getFeedViewerSets->forViewer($viewer->playerId) : new FeedViewerSets(),
            preferences: $preferences,
        );
    }

    /**
     * The planned cards with their rows read in full: the page's time range in one statement, live - privacy is checked
     * again, so a block made since the plan applies at once. A row gone since drops out of its card; an empty card goes.
     *
     * @param list<FeedPlannedCard> $planned in reading order
     * @return list<FeedCard>
     */
    private function hydrate(array $planned, FeedQuery $query, null|DateTimeImmutable $top, FeedPlanContext $context): array
    {
        if ($planned === []) {
            return [];
        }

        $oldest = min(array_map(static fn (FeedPlannedCard $card): int => $card->oldestAt->getTimestamp(), $planned));
        $range = new FeedQuery(
            viewerId: $query->viewerId,
            viewerCountry: $query->viewerCountry,
            followedIds: $query->followedIds,
            chip: $query->chip,
            preferences: $query->preferences,
            // Rows at the cursor's moment may belong to a card under it (the same moment, a smaller first row id)
            before: $top !== null ? new FeedCursor($top, self::LAST_ID) : null,
            after: null,
            notBefore: max($query->notBefore, (new DateTimeImmutable('@' . $oldest))->setTimezone(new DateTimeZone('UTC'))),
            limit: self::WINDOW_ROWS,
            writtenAfterId: $query->writtenAfterId,
            upToId: $query->upToId,
        );

        $rows = [];

        foreach ($this->getHomeFeedRows->pageRead($range, shareable: false)['rows'] as $row) {
            $rows[$row->id] = $row;
        }

        $cards = [];

        foreach ($planned as $card) {
            $cardRows = [];

            foreach ($card->rowIds as $id) {
                if (isset($rows[$id])) {
                    $cardRows[] = $rows[$id];
                }
            }

            if ($cardRows === []) {
                continue;
            }

            $first = $cardRows[0];

            if (in_array($card->type, [FeedCard::FINISH, FeedCard::LISTING, FeedCard::ROUND_RESULTS], true)) {
                $cards[] = new FeedCard(
                    type: $card->type,
                    domId: 'feed-card-' . $first->id,
                    at: $first->occurredAt,
                    row: $first,
                    reason: $card->reason,
                    extra: FeedAssembler::viewerSecondsOf($first, $context->viewerId, $context->sets),
                    moment: FeedAssembler::momentOf($first, $context->preferences),
                );

                continue;
            }

            // A group left with fewer than 3 results (rows hidden since the plan - a block, a profile made private): its
            // rows as cards of their own, a group never says more than it shows
            if (count($cardRows) < FeedPlanner::GROUP_MIN_RESULTS) {
                foreach ($cardRows as $row) {
                    $cards[] = new FeedCard(
                        type: FeedCard::FINISH,
                        domId: 'feed-card-' . $row->id,
                        at: $row->occurredAt,
                        row: $row,
                        reason: in_array($card->reason, [FeedCard::REASON_OWN, FeedCard::REASON_FOLLOWED], true) ? $card->reason : FeedCard::REASON_CHIP,
                        extra: FeedAssembler::viewerSecondsOf($row, $context->viewerId, $context->sets),
                        moment: FeedAssembler::momentOf($row, $context->preferences),
                    );
                }

                continue;
            }

            // A busy card names its player: one who turned private since the plan becomes a plain list ("N more")
            $type = $card->type === FeedCard::BUSY && ($first->actor === null || $first->actor->isPrivate) ? FeedCard::MORE : $card->type;

            $cards[] = new FeedCard(
                type: $type,
                // The first row's id: every row is in one card only, so the id is unique in the list and in "↑ N new"
                domId: match ($type) {
                    FeedCard::BUSY => 'feed-busy-',
                    FeedCard::PUZZLE_GROUP => 'feed-group-',
                    default => 'feed-more-',
                } . $first->id,
                at: $first->occurredAt,
                rows: $cardRows,
                reason: $type === FeedCard::MORE ? '' : $card->reason,
                extra: $type === FeedCard::BUSY ? FeedAssembler::viewerSecondsOfSession($cardRows, $context->viewerId, $context->sets) : [],
            );
        }

        return $cards;
    }

    /**
     * Whether a row of the slice (newest first) came after the seen mark and is somebody else's - the viewer's own
     * finish logged since is no news to them
     *
     * @param list<FeedCandidate> $rows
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
     * An earlier day of the All chip, complete and most recent first (Jan 2026-12-09): the viewer's local day read whole
     * under the reading's mark, grouped by FeedPlanner as the 24 hours are, and paged by the same keyset over its cards
     * (25 cards or 150 rows). The first page of a day opens with its header. The first earlier day ends where the
     * window starts. A day with nothing to show is skipped by one probe - the newest row under it, over the rest of the
     * log - so a quiet stretch (or a narrow "Finishes from") never gives a run of empty pages. A page never runs into
     * the next day: the day after is the next page.
     *
     * @param list<string> $followedIds
     */
    private function earlierDayPage(null|PlayerProfile $viewer, FeedCursor $cursor, FeedPreferences $preferences, array $followedIds, DateTimeImmutable $now): FeedPage
    {
        $zone = self::zoneOf($viewer);
        $logStart = $now->modify('-' . self::LOG_DAYS . ' days');
        $mark = $this->pageMark($cursor, $now);
        $windowEdge = $this->windowEdge($mark);
        $context = null;

        // A day's start: everything under the edge where the page above ended. A card of a day: the rest of its day
        // under that card (the day's end, or the window's edge on the first earlier day)
        if ($cursor->id === self::LAST_ID) {
            $upper = min($cursor->occurredAt, $windowEdge);
            $after = null;
        } else {
            $upper = min(FeedAssembler::localDay($cursor->occurredAt, $zone)->modify('+1 day')->setTimezone(new DateTimeZone('UTC')), $windowEdge);
            $after = $cursor;
        }

        for ($days = 0; $days < self::MAX_DAYS_A_PAGE && $upper > $logStart; $days++) {
            $day = FeedAssembler::localDay($upper->modify('-1 second'), $zone);
            $dayStart = $day->setTimezone(new DateTimeZone('UTC'));
            $notBefore = $dayStart < $logStart ? $logStart : $dayStart;
            // (moment, id) under (upper, the smallest id): the rows strictly before the edge
            $query = self::withMark($this->query($viewer, FeedChip::All, $preferences, new FeedCursor($upper, self::FIRST_ID), null, $notBefore, self::WINDOW_ROWS), $mark);
            $candidates = $this->getHomeFeedRows->candidates($query, firstPage: false)['rows'];
            $cards = [];
            $last = null;
            $more = false;

            if ($candidates !== []) {
                $context ??= $this->planContext($viewer, $preferences, $followedIds);
                $page = $this->planner->plan($candidates, $context)->page($after?->occurredAt, $after?->id, FeedAssembler::CARDS_PER_PAGE);
                $cards = $this->hydrate($page['cards'], $query, $after === null ? $upper : $after->occurredAt, $context);
                $last = $page['last'];
                $more = $page['more'];
            }

            $next = $more && $last !== null
                ? new FeedCursor($last->at, $last->firstRowId(), $mark)
                : ($notBefore > $logStart ? new FeedCursor($notBefore, self::LAST_ID, $mark) : null);

            if ($cards === [] && $more === false) {
                // Nothing (left) to show on this day: on to the day of the newest row under it, if the log has one
                $probe = $this->getHomeFeedRows->candidates(
                    self::withMark($this->query($viewer, FeedChip::All, $preferences, new FeedCursor($notBefore, self::FIRST_ID), null, $logStart, 1), $mark),
                    firstPage: false,
                )['rows'][0] ?? null;
                $upper = $probe === null
                    ? $logStart
                    : min(FeedAssembler::localDay($probe->occurredAt, $zone)->modify('+1 day')->setTimezone(new DateTimeZone('UTC')), $notBefore);
                $after = null;

                continue;
            }

            if ($after === null) {
                array_unshift($cards, new FeedCard(
                    type: FeedCard::EARLIER_DAY,
                    domId: 'feed-day-' . $day->format('Y-m-d'),
                    at: $day,
                    extra: [
                        'records' => count(array_filter($candidates, static fn (FeedCandidate $row): bool => $row->facts->isRecordType())),
                        'photos' => count(array_filter($candidates, static fn (FeedCandidate $row): bool => $row->hasPhoto)),
                        'finishes' => count(array_filter($candidates, static fn (FeedCandidate $row): bool => $row->isFinish())),
                    ],
                ));
            }

            if ($next === null) {
                $cards[] = new FeedCard(type: FeedCard::END, domId: 'feed-end', at: $logStart, extra: ['following' => false]);
            }

            return new FeedPage(cards: $cards, nextCursor: $next, topCursor: null, showMore: self::waitsForTap($next, $windowEdge), cardLines: $context->sets->cardLines ?? []);
        }

        if ($upper > $logStart) {
            // A long quiet stretch: the next page goes on from there
            $next = new FeedCursor($upper, self::LAST_ID, $mark);

            return new FeedPage(cards: [], nextCursor: $next, topCursor: null, showMore: self::waitsForTap($next, $windowEdge));
        }

        return new FeedPage(
            cards: [new FeedCard(type: FeedCard::END, domId: 'feed-end', at: $logStart, extra: ['following' => false])],
            nextCursor: null,
            topCursor: null,
        );
    }

    /**
     * The web loads earlier days by itself for ENDLESS_EARLIER_DAYS days under the window, then each next page waits for
     * "Show more" (the footer stays reachable); the apps never wait
     */
    private static function waitsForTap(null|FeedCursor $next, DateTimeImmutable $windowEdge): bool
    {
        return $next !== null && $next->occurredAt < $windowEdge->modify('-' . self::ENDLESS_EARLIER_DAYS . ' days');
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
        $sets = $this->chipSets($viewer, $chip);
        $cards = $this->assembler->plain($rows, $viewer?->playerId, $followedIds, $chip, $preferences, $sets);

        // The questions routed to the viewer: the two people chips only - a content chip stays pure (D-card-chips)
        if ($chip === FeedChip::Following && $cursor === null && $viewer !== null) {
            $cards = $this->withQuestionCards($cards, $viewer, $preferences);
        }

        if ($more === false) {
            $cards[] = new FeedCard(type: FeedCard::END, domId: 'feed-end', at: $now, extra: ['following' => $chip === FeedChip::Following, 'empty' => $cursor === null && $rows === []]);
        }

        return new FeedPage(
            cards: $cards,
            nextCursor: $more ? self::cursorOf(end($rows) ?: null) : null,
            topCursor: $cursor === null ? self::topCursor($rows[0] ?? null, $now, $read['readMark']) : null,
            cardLines: $sets->cardLines,
        );
    }

    /**
     * The viewer's own times for a chip's finishes, one statement - none for a guest, and Market has no finishes
     */
    private function chipSets(null|PlayerProfile $viewer, FeedChip $chip): FeedViewerSets
    {
        return $viewer !== null && $chip !== FeedChip::Market ? $this->getFeedViewerSets->forViewer($viewer->playerId) : new FeedViewerSets();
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

        return self::atTheirMoments($cards, $extra);
    }

    /**
     * Questions routed to the viewer that still need help (docs/features/home-feed/phase-5-puzzle-qa.md "The feed card"):
     * at most 2, while puzzle Q&A is visible and "Questions for you" is on - each at its ask moment, like the beat cards
     *
     * @param list<FeedCard> $cards
     * @return list<FeedCard>
     */
    private function withQuestionCards(array $cards, PlayerProfile $viewer, FeedPreferences $preferences): array
    {
        if ($this->puzzleQaFeature->isVisible() === false || $preferences->isOn(FeedCardKind::Questions) === false) {
            return $cards;
        }

        $extra = [];

        foreach ($this->getQuestionsForYou->forViewer($viewer->playerId, $preferences->hiddenPlayerIds) as $question) {
            $extra[] = new FeedCard(type: FeedCard::QUESTION, domId: 'feed-question-' . $question->questionId, at: $question->askedAt, question: $question);
        }

        return self::atTheirMoments($cards, $extra);
    }

    /**
     * Each extra card at its moment; one older than the page goes last
     *
     * @param list<FeedCard> $cards
     * @param list<FeedCard> $extra
     * @return list<FeedCard>
     */
    private static function atTheirMoments(array $cards, array $extra): array
    {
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

    private function query(null|PlayerProfile $viewer, FeedChip $chip, FeedPreferences $preferences, null|FeedCursor $before, null|FeedCursor $after, DateTimeImmutable $notBefore, int $limit): FeedQuery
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
    private static function topCursor(null|FeedRow|FeedCandidate $first, DateTimeImmutable $now, string $readMark): FeedCursor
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
        return new DateTimeZone(TimezoneIdentifier::normalize($viewer?->timezone)
            ?? TimezoneIdentifier::mainOf($viewer?->country)
            ?? 'UTC');
    }
}
