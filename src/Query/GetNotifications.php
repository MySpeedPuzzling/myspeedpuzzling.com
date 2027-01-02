<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Services\StopwatchJoinRules;
use SpeedPuzzling\Web\Services\StopwatchSameClock;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\FollowedTimesPerson;
use SpeedPuzzling\Web\Results\NotificationFoldPeople;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Services\BorrowRequest\ClubsAskSql;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\ResultSocial\ResultCommentRules;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaRules;
use SpeedPuzzling\Web\Value\BellCount;
use SpeedPuzzling\Web\Value\MonthRecapCalendar;
use SpeedPuzzling\Web\Value\NotificationList;
use SpeedPuzzling\Web\Value\NotificationLook;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PuzzleArtists;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;
use SpeedPuzzling\Web\Value\QuietNotice;

readonly final class GetNotifications
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
        private PuzzleQaFeature $puzzleQaFeature,
        private GetPublicParticipantNames $getPublicParticipantNames,
        private GetEventReminderFacts $getEventReminderFacts,
        private GetEventsOfPeopleNow $getEventsOfPeopleNow,
        private GetForgottenStopwatches $getForgottenStopwatches,
        private GetStopwatchInvitations $getStopwatchInvitations,
        private GetToldWishlistOffers $getToldWishlistOffers,
        private GetYearAgoResults $getYearAgoResults,
        private StopwatchSameClock $stopwatchSameClock,
    ) {
    }

    /**
     * The bell shows "99+" from this many on: counting stops there.
     */
    public const int BADGE_CAP = 100;

    /** The bell's line shows so many faces, of the people behind so many of the newest times */
    private const int FACES = 3;
    private const int FACES_FROM = 20;

    /** So many of a fold's rows come with it, the rest once it is opened and scrolled to */
    public const int FOLD_ROWS = 20;

    /** NotificationLook::isNew() in SQL */
    private const string IS_NEW = '(notification.read_at IS NULL OR notification.read_at >= :since::timestamp)';

    /**
     * What is unread, of every kind or in one of the two lists, counted up to BADGE_CAP only. The bell itself:
     * bellForPlayer(). Until 2026-12-17 this was the bell: 1,028 players hold more than 100 unread notifications and
     * one 18k - counting them all took up to 31 ms on every page they open, the first 100 take 0.08 ms (production,
     * 2026-10-26). custom_notification_unread (player_id WHERE read_at IS NULL) finds the rows - `SELECT 1`, not the id.
     * Since phase 3 of the home feed the count reads each unread row's `type` too (socialRowsShown(): the badge leaves
     * out what the list leaves out), so it is no longer index-only: at most BADGE_CAP heap reads - 0.5-0.7 ms and 62
     * buffers for the reader with 19k unread (production, 2026-12-10, phase-4-comments.md "Production EXPLAINs").
     */
    public function countUnreadForPlayer(string $playerId, null|NotificationList $list = null): int
    {
        return $this->countUnread($playerId, $this->notHidden(), $list);
    }

    /**
     * The bell on every page (docs/features/notifications.md "The bell's count"): how much of what is unread is about the
     * reader (up to BADGE_CAP), and whether a puzzler they follow finished something.
     */
    public function bellForPlayer(string $playerId): BellCount
    {
        return $this->bell($playerId, $this->notHidden());
    }

    /**
     * The same bell for a reader who is not this request's viewer - the live bell (docs/features/notifications.md
     * "Live badge") publishes a player's bell from the request of whoever commented or applauded, or from a worker
     * that has no viewer at all. The hidden-player rule then comes from the reader's own blocks, read in the same
     * statement (HiddenPlayers::sqlExcludeBlockedBy()), never from the request's viewer: exactly what the reader's
     * own page shows.
     */
    public function bellForReader(string $playerId): BellCount
    {
        return $this->bell($playerId, self::notHiddenForReader());
    }

    private function bell(string $playerId, string $notHidden): BellCount
    {
        $aboutYou = $this->sqlUnread($notHidden, NotificationList::AboutYou);
        $followedTimes = NotificationList::FollowedTimes->sql('type');

        $query = <<<SQL
SELECT counted.*, EXISTS (
    SELECT 1
    FROM notification
    WHERE player_id = :playerId
        AND read_at IS NULL
        AND {$followedTimes}
        {$notHidden}
) AS finishes
FROM ({$aboutYou}) counted
SQL;

        /** @var array{unread: int, quiet: int, finishes: bool} $row */
        $row = $this->database->executeQuery($query, $this->unreadParameters($playerId))->fetchAssociative();

        return new BellCount($row['quiet'] === 0 ? $row['unread'] : $this->countWithQuiet($playerId, $notHidden, NotificationList::AboutYou), $row['finishes']);
    }

    /**
     * The applauded finishes of one month the reader has not seen in the bell yet, the newest first: the phone's one note tells
     * them all (PushOnNotificationCreated), as the bell's newest row does. Asked from a worker without a viewer, so the reader's
     * own blocks count.
     *
     * @return list<string> their notifications, for peopleOfFolds()
     */
    public function unreadApplause(string $playerId, DateTimeImmutable $monthBegan): array
    {
        $notHidden = self::notHiddenForReader();
        $socialShown = $this->socialRowsShown();

        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            <<<SQL
SELECT id
FROM notification
WHERE player_id = :playerId
    AND read_at IS NULL
    AND type = 'ResultReactions'
    AND notified_at >= :monthBegan
    {$notHidden}
    {$socialShown}
ORDER BY notified_at DESC, id DESC
SQL,
            ['playerId' => $playerId, 'monthBegan' => self::utc($monthBegan), 'now' => $this->clock->now()->format('Y-m-d H:i:s')],
        );

        return $ids;
    }

    /**
     * What is new in one of the lists in a look that goes on ("Show new", "Show all", Back - docs/features/notifications.md "New and seen"): unread
     * or read since it began, up to BADGE_CAP. Reads the reader's whole history (12 ms for the heaviest) - the first
     * load of a look counts its unread rows instead (countUnreadForPlayer()).
     */
    public function countNewSince(string $playerId, DateTimeImmutable $since, NotificationList $list): int
    {
        return $this->countUnread($playerId, $this->notHidden(), $list, $since);
    }

    private function countUnread(string $playerId, string $notHidden, null|NotificationList $list, null|DateTimeImmutable $since = null): int
    {
        /** @var array{unread: int, quiet: int} $row */
        $row = $this->database->executeQuery($this->sqlUnread($notHidden, $list, $since), $this->unreadParameters($playerId, $since))->fetchAssociative();

        return $row['quiet'] === 0 ? $row['unread'] : $this->countWithQuiet($playerId, $notHidden, $list, $since);
    }

    /**
     * The count again, now asking the quiet notices whether they are still there. Only with one of them among the rows counted: planning
     * their conditions takes longer than the count itself, on every page of everybody, and hardly anybody has such a line unread.
     */
    private function countWithQuiet(string $playerId, string $notHidden, null|NotificationList $list, null|DateTimeImmutable $since = null): int
    {
        /** @var array{unread: int, quiet: int} $row */
        $row = $this->database
            ->executeQuery($this->sqlUnread($notHidden . $this->quietRowsShown(), $list, $since), $this->unreadParameters($playerId, $since))
            ->fetchAssociative();

        return $row['unread'];
    }

    /**
     * One row: what is unread, up to BADGE_CAP, and how many quiet notices (docs/features/quiet-notices.md) are among it
     */
    private function sqlUnread(string $shown, null|NotificationList $list, null|DateTimeImmutable $since = null): string
    {
        $onlyList = $list === null ? '' : 'AND ' . $list->sql('type');
        $isNew = $since === null ? 'read_at IS NULL' : '(read_at IS NULL OR read_at >= :since::timestamp)';
        $socialShown = $this->socialRowsShown();
        $quietTypes = "'" . implode("', '", array_map(static fn (QuietNotice $notice): string => $notice->line()->value, QuietNotice::cases())) . "'";
        $cap = self::BADGE_CAP;

        return <<<SQL
SELECT COUNT(*) AS unread, COUNT(*) FILTER (WHERE capped.type IN ({$quietTypes})) AS quiet
FROM (
    SELECT type
    FROM notification
    WHERE player_id = :playerId
        AND {$isNew}
        {$onlyList}
        {$shown}
        {$socialShown}
    LIMIT {$cap}
) capped
SQL;
    }

    /**
     * @return array<string, string>
     */
    private function unreadParameters(string $playerId, null|DateTimeImmutable $since = null): array
    {
        return [
            'playerId' => $playerId,
            // The puzzle Q&A arm reads whether the question's puzzle is secret now (socialRowsShown())
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ] + ($since === null ? [] : ['since' => self::utc($since)]);
    }

    public function getOldestUnreadNotifiedAtForPlayer(string $playerId): null|DateTimeImmutable
    {
        $notHidden = $this->notHidden();
        $socialShown = $this->socialRowsShown() . $this->quietRowsShown();

        $query = <<<SQL
SELECT MIN(notified_at)
FROM notification
WHERE player_id = :playerId
    AND read_at IS NULL
    {$notHidden}
    {$socialShown}
SQL;

        $result = $this->database
            ->executeQuery($query, [
                'playerId' => $playerId,
                // The puzzle Q&A arm reads whether the question's puzzle is secret now (socialRowsShown())
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchOne();

        if (!is_string($result)) {
            return null;
        }

        return new DateTimeImmutable($result);
    }

    /**
     * The newest first - with a look what belongs to its top: news about the reader (new, or of today), then the new
     * finishes, then the rest (docs/features/notifications.md "The headings"). NotificationListBuilder puts them
     * under their headings.
     *
     * With a look the limit and the offset count places: a fold is one, however many rows it brings (places()).
     *
     * @param null|NotificationList $list one of the two lists alone, null = everything
     * @return array<PlayerNotification>
     */
    public function forPlayer(string $playerId, int $limit, int $offset = 0, null|NotificationLook $look = null, null|NotificationList $list = null): array
    {
        return $this->page($playerId, $limit, $offset, null, $look, $list);
    }

    /**
     * Whether the reader has any time of a followed puzzler, old ones too: something for the bell's line to lead to
     */
    public function hasFollowedTimes(string $playerId): bool
    {
        $followedTimes = NotificationList::FollowedTimes->sql('type');
        $notHidden = $this->notHidden();

        return $this->database
            ->executeQuery("SELECT EXISTS (SELECT 1 FROM notification WHERE player_id = :playerId AND {$followedTimes} {$notHidden})", ['playerId' => $playerId])
            ->fetchOne() === true;
    }

    /**
     * The faces on the bell's line (docs/features/notifications.md "The line"): who saved the newest times that are new to
     * the look, each once. Whoever the list calls "Hidden Puzzler" has no face here, and nobody hidden from the reader has.
     *
     * @return list<FollowedTimesPerson>
     */
    public function peopleOfNewFollowedTimes(string $playerId, NotificationLook $look): array
    {
        $followedTimes = NotificationList::FollowedTimes->sql('notification.type');
        $isNew = self::IS_NEW;
        $notHidden = $this->notHidden();
        $playerNotHidden = $this->hiddenPlayers->sqlExclude('player.id');
        $playerIsPublic = $this->privateProfileAccess->sqlIsPublic('player');
        $newest = self::FACES_FROM;
        $faces = self::FACES;

        $query = <<<SQL
WITH newest AS MATERIALIZED (
    SELECT notification.target_solving_time_id, notification.notified_at
    FROM notification
    WHERE notification.player_id = :playerId
        AND {$followedTimes}
        AND {$isNew}
        {$notHidden}
    ORDER BY notification.notified_at DESC, notification.id DESC
    LIMIT {$newest}
)
SELECT player.id, player.name, player.code, player.avatar, player.country
FROM newest
    INNER JOIN puzzle_solving_time ON puzzle_solving_time.id = newest.target_solving_time_id
    INNER JOIN player ON player.id = puzzle_solving_time.player_id
WHERE {$playerIsPublic}
    {$playerNotHidden}
GROUP BY player.id
ORDER BY MAX(newest.notified_at) DESC, player.id
LIMIT {$faces}
SQL;

        /** @var list<array{id: string, name: null|string, code: string, avatar: null|string, country: null|string}> $rows */
        $rows = $this->database
            ->executeQuery($query, ['playerId' => $playerId, 'since' => self::utc($look->since)])
            ->fetchAllAssociative();

        return array_map(FollowedTimesPerson::fromDatabaseRow(...), $rows);
    }

    /**
     * One notification of the player, as its bell row shows it - for its push (docs/features/mobile-apps/push-notifications.md).
     * Null when a branch drops it (its target vanished). Run without a viewer (the async worker), nobody is unmasked:
     * private players come back without a name.
     */
    public function oneForPlayer(string $playerId, string $notificationId): null|PlayerNotification
    {
        return $this->page($playerId, 1, 0, $notificationId)[0] ?? null;
    }

    /**
     * The rows of one fold from the offset on: what it did not bring along (FOLD_ROWS)
     *
     * @return array<PlayerNotification>
     */
    public function ofFold(string $playerId, string $foldKey, int $offset, NotificationLook $look): array
    {
        return $this->page($playerId, self::FOLD_ROWS, $offset, null, $look, NotificationList::AboutYou, $foldKey);
    }

    /**
     * @return array<PlayerNotification>
     */
    private function page(string $playerId, int $limit, int $offset, null|string $notificationId, null|NotificationLook $look = null, null|NotificationList $list = null, null|string $foldKey = null): array
    {
        // Lending and rating notifications are left alone: bilateral history stays readable
        // A private solver stays masked for a reader who is not on their allow list. The editor of a
        // shared time is named to the group on purpose (docs/features/group-time-editing.md)
        $targetIsPrivate = "(notification.actor_player_id IS NULL AND {$this->privateProfileAccess->sqlIsPrivate('player')})";
        $solvingTimeNotHidden = $this->hiddenPlayers->sqlExclude('player.id')
            . $this->hiddenPlayers->sqlExcludeTeam('puzzle_solving_time.team');
        $initiatorNotHidden = $this->hiddenPlayers->sqlExclude('initiator.id');
        $actorNotHidden = $this->hiddenPlayers->sqlExclude('actor.id');
        $actorIsPrivate = $this->privateProfileAccess->sqlIsPrivate('actor');
        $asClub = "(club.id IS NOT NULL AND notification.type <> 'BorrowRequested')";
        // A librarian is told of the puzzles asked for from their collection, never that there are more (organization-collections.md
        // O30). Nothing of it theirs any more: "a puzzle", which was true
        $toLibrarian = "(borrow_request.organization_id IS NOT NULL AND notification.type = 'BorrowRequested'"
            . ' AND EXISTS (SELECT 1 FROM borrow_request_item item WHERE item.request_id = borrow_request.id AND item.librarians_read)'
            . ' AND NOT ' . CollectionAccess::sqlOnTeam('borrow_request.organization_id', ':playerId') . ')';
        $isForLibrarian = ClubsAskSql::isForLibrarian('item', ':playerId');
        $reactorIsPrivate = $this->privateProfileAccess->sqlIsPrivate('np');
        $applauderNotBlocked = HiddenPlayers::sqlExcludeBlockedBy('rr.player_id', 'notification.player_id');
        $commenterIsPrivate = $this->privateProfileAccess->sqlIsPrivate('cp');
        $commentsForReader = self::commentsForReader('c', 'puzzle_solving_time');
        $qaAnswersForReader = self::qaAnswersForReader('qa_ans', 'qa_question');
        $qaAnswersForReaderPerson = self::qaAnswersForReader('qa_person', 'qa_question');
        $qaAnswerShownToReader = PuzzleQaRules::sqlShown('qa_ans', 'notification.player_id', '') . ' AND ' . PuzzleQaRules::sqlNoBlockEitherWay('qa_ans.player_id', 'notification.player_id');
        $qaRetiredAt = GetQuestionsForYou::RETIRED_AT;
        // Asked: the asker is named only when public by their OWN setting (the push reveals nobody - the "faster than
        // you" precedent); answered / helpful: the viewer's usual masking. Never somebody blocked either way
        $qaPersonHidden = "(qa_player.id IS NULL OR (notification.type = 'PuzzleQuestionAsked' AND NOT " . PrivateProfileAccess::sqlPublicByOwnSetting('qa_player') . ")"
            . " OR (notification.type <> 'PuzzleQuestionAsked' AND {$this->privateProfileAccess->sqlIsPrivate('qa_player')})"
            . ' OR NOT ' . PuzzleQaRules::sqlNoBlockEitherWay('qa_player.id', 'notification.player_id') . ')';

        $notHidden = $this->notHidden();
        $socialShown = $this->socialRowsShown() . $this->quietRowsShown();
        // Also an approved puzzle hidden by hand (PuzzleSecrecy does not call it secret): until 2026-12 the row showed its
        // brand only, naming it must not tell more than its own page does
        $puzzleIsSecret = '(' . PuzzleSecrecy::sqlSecret('puzzle') . ' OR (puzzle.hide_until IS NOT NULL AND puzzle.hide_until > :now::timestamp))';
        // Its name or its picture alone, whoever hid it: the rule of the box's page
        $suggestedIsHidden = PuzzleArtists::sqlHidden('now_puzzle');
        $insideIsHidden = PuzzleArtists::sqlHidden('inside_puzzle');
        $onlyOne = $notificationId !== null ? 'AND notification.id = :notificationId' : '';
        $onlyThese = $list === null ? '' : 'AND ' . $list->sql('notification.type');
        $page = $look === null ? self::rowsByTime($onlyOne . $onlyThese . $notHidden . $socialShown) : self::places($onlyThese . $notHidden . $socialShown, $foldKey);

        // The page is picked from the reader's notifications alone, then only its rows are joined: a branch never reads
        // the reader's whole history (up to 22k rows), and the planner never starts a branch from another index of the
        // 4.5M-row table - a new target_* column has no statistics for weeks (docs/features/notifications.md)
        $query = <<<SQL
{$page}
SELECT combined_notifications.*, page.position, page.fold, page.fold_size, page.fold_new, page.fold_ids FROM (
    -- Puzzle solving notifications
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        player.id AS target_player_id,
        CASE WHEN {$targetIsPrivate} THEN NULL ELSE player.name END AS target_player_name,
        player.code AS target_player_code,
        CASE WHEN {$targetIsPrivate} THEN NULL ELSE player.country END AS target_player_country,
        CASE WHEN {$targetIsPrivate} THEN NULL ELSE player.avatar END AS target_player_avatar,
        {$targetIsPrivate} AS target_player_is_private,
        puzzle.id AS puzzle_id,
        puzzle.name AS puzzle_name,
        -- Kept secret now (PuzzleSecrecy): a followed puzzler's finish does not name it
        {$puzzleIsSecret} AS puzzle_is_secret,
        manufacturer.name AS manufacturer_name,
        puzzle.pieces_count,
        puzzle_solving_time.seconds_to_solve AS time,
        puzzle_solving_time.pieces_placed,
        puzzle_solving_time.finished_later_seconds,
        puzzle_solving_time.first_attempt,
        puzzle_solving_time.unboxed,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
        puzzle_solving_time.puzzling_team_id::varchar AS team_id,
        -- An imported event result's notifications name its team and event (docs/features/event-results-import/README.md)
        CASE WHEN notification.type IN ('EventResultClaimed', 'EventResultClaimRemoved') THEN (SELECT puzzling_team.name FROM puzzling_team WHERE puzzling_team.id = puzzle_solving_time.puzzling_team_id) END AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        CASE
            WHEN puzzle_solving_time.team IS NOT NULL THEN JSON_AGG(
                JSON_BUILD_OBJECT(
                    'player_id', player_elem.player ->> 'player_id',
                    'player_name', COALESCE(p.name, player_elem.player ->> 'player_name'),
                    'player_code', p.code,
                    'player_country', p.country,
                    'player_avatar', p.avatar,
                    'is_private', {$this->privateProfileAccess->sqlIsPrivate('p')}
                ) ORDER BY player_elem.ordinality
            )
        END AS players,
        -- Lending fields (NULL for puzzle solving notifications)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL for puzzle solving notifications)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL for puzzle solving notifications)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL for puzzle solving notifications)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        CASE WHEN notification.type IN ('EventResultClaimed', 'EventResultClaimRemoved') THEN (SELECT competition.name FROM competition WHERE competition.id = puzzle_solving_time.competition_id) END AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- ResultReactions (docs/features/home-feed/phase-3-reactions-share.md): the applause count NOW and the newest applauder the reader may name - not private to the reader and no block either
        -- way (the worker reveals nobody, so a push never names a private applauder)
        CASE WHEN notification.type = 'ResultReactions' THEN (
            SELECT COUNT(rr.id) FROM result_reaction rr WHERE rr.solving_time_id = puzzle_solving_time.id AND rr.kind = 'applause'{$applauderNotBlocked}
        ) END AS reaction_applause,
        named.id AS reaction_named_player_id,
        named.name AS reaction_named_player_name,
        named.code AS reaction_named_player_code,
        named.avatar AS reaction_named_player_avatar,
        named.country AS reaction_named_player_country,
        -- FasterThanYou: the reader's solo timed best on the puzzle now ("vs your 41:12" while it is still slower)
        CASE WHEN notification.type = 'FasterThanYou' THEN (
            SELECT MIN(mine.seconds_to_solve)
            FROM puzzle_solving_time mine
            WHERE mine.player_id = notification.player_id
                AND mine.puzzle_id = puzzle_solving_time.puzzle_id
                AND mine.puzzling_type = 'solo'
                AND mine.seconds_to_solve IS NOT NULL
                AND mine.suspicious = false
                AND mine.pieces_placed IS NULL
        ) END AS faster_your_seconds,
        puzzle_solving_time.tracked_at AS result_tracked_at,
        puzzle_solving_time.id AS result_time_id,
        -- ResultComments / ResultCommentReplies (docs/features/home-feed/phase-4-comments.md "Notifications"): read
        -- now with the thread's rules for the reader - how many other people wrote, and the newest comment WITH its own
        -- author (newest_comment below): named only when that author is not private to the reader (never blocked
        -- either way - the worker reveals nobody), so a quote never sits under somebody else's name
        CASE WHEN notification.type IN ('ResultComments', 'ResultCommentReplies') THEN (
            SELECT COUNT(DISTINCT c.player_id) FROM result_comment c WHERE {$commentsForReader}
        ) END AS comment_count,
        newest_comment.named_id AS comment_named_player_id,
        newest_comment.named_name AS comment_named_player_name,
        newest_comment.named_code AS comment_named_player_code,
        newest_comment.named_avatar AS comment_named_player_avatar,
        newest_comment.named_country AS comment_named_player_country,
        newest_comment.content AS comment_text,
        newest_comment.id AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    LEFT JOIN puzzle_solving_time ON notification.target_solving_time_id = puzzle_solving_time.id
    INNER JOIN puzzle ON puzzle.id = puzzle_solving_time.puzzle_id
    -- The "target player" is who the notification is about: the group member who edited the time
    -- when there is an actor, otherwise whoever tracked it
    INNER JOIN player ON player.id = COALESCE(notification.actor_player_id, puzzle_solving_time.player_id)
    INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
    LEFT JOIN LATERAL json_array_elements(puzzle_solving_time.team -> 'puzzlers') WITH ORDINALITY AS player_elem(player, ordinality) ON true
    LEFT JOIN player p ON p.id = (player_elem.player ->> 'player_id')::UUID
    LEFT JOIN LATERAL (
        SELECT np.id, np.name, np.code, np.avatar, np.country
        FROM result_reaction rr
            INNER JOIN player np ON np.id = rr.player_id
        WHERE notification.type = 'ResultReactions'
            AND rr.solving_time_id = puzzle_solving_time.id
            AND rr.kind = 'applause'
            AND {$reactorIsPrivate} = false
            AND NOT EXISTS (
                SELECT 1 FROM user_block ub
                WHERE (ub.blocker_id = notification.player_id AND ub.blocked_id = np.id)
                    OR (ub.blocker_id = np.id AND ub.blocked_id = notification.player_id)
            )
        ORDER BY rr.created_at DESC, rr.id DESC
        LIMIT 1
    ) named ON true
    LEFT JOIN LATERAL (
        SELECT
            c.id,
            c.content,
            CASE WHEN {$commenterIsPrivate} THEN NULL ELSE cp.id END AS named_id,
            CASE WHEN {$commenterIsPrivate} THEN NULL ELSE cp.name END AS named_name,
            CASE WHEN {$commenterIsPrivate} THEN NULL ELSE cp.code END AS named_code,
            CASE WHEN {$commenterIsPrivate} THEN NULL ELSE cp.avatar END AS named_avatar,
            CASE WHEN {$commenterIsPrivate} THEN NULL ELSE cp.country END AS named_country
        FROM result_comment c
            INNER JOIN player cp ON cp.id = c.player_id
        WHERE notification.type IN ('ResultComments', 'ResultCommentReplies')
            AND {$commentsForReader}
        ORDER BY c.created_at DESC, c.id DESC
        LIMIT 1
    ) newest_comment ON true
    WHERE notification.target_solving_time_id IS NOT NULL
        -- The reader's own, with nobody to name: below, with the ones without a person
        AND notification.type <> 'YearAgo'
        {$solvingTimeNotHidden}
    GROUP BY notification.id, notification.player_id, notification.notified_at, notification.read_at, notification.type, notification.actor_player_id, puzzle_solving_time.id, puzzle.id, manufacturer.id, player.id, named.id, named.name, named.code, named.avatar, named.country, newest_comment.id, newest_comment.content, newest_comment.named_id, newest_comment.named_name, newest_comment.named_code, newest_comment.named_avatar, newest_comment.named_country

    UNION ALL

    -- Lending notifications
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        -- Puzzle solving fields (NULL for lending notifications)
        -- Who the row shows: the other side of the hand-over. Named either way (bilateral history); private to the reader = no link
        lending_person.id AS target_player_id,
        lending_person.name AS target_player_name,
        lending_person.code AS target_player_code,
        lending_person.country AS target_player_country,
        lending_person.avatar AS target_player_avatar,
        {$this->privateProfileAccess->sqlIsPrivate('lending_person')} AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields - a player without a name as "#CODE" (PlayerDisplayName), kept in SQL here: a raw code column
        -- would need a NULL in every branch of this UNION
        lpt.id AS transfer_id,
        lpt.transfer_type,
        lpt.from_player_id,
        COALESCE(NULLIF(BTRIM(from_player.name), ''), '#' || UPPER(from_player.code), lpt.from_player_name) AS from_player_name,
        from_player.avatar AS from_player_avatar,
        lpt.to_player_id,
        COALESCE(NULLIF(BTRIM(to_player.name), ''), '#' || UPPER(to_player.code), lpt.to_player_name) AS to_player_name,
        to_player.avatar AS to_player_avatar,
        COALESCE(lpt.owner_player_id, lp.owner_player_id) AS owner_player_id,
        COALESCE(NULLIF(BTRIM(owner_player.name), ''), '#' || UPPER(owner_player.code), lpt.owner_name, lp.owner_name) AS owner_player_name,
        puzzle.id AS lending_puzzle_id,
        puzzle.name AS lending_puzzle_name,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS lending_puzzle_image,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS lending_puzzle_image_ratio,
        manufacturer.name AS lending_manufacturer_name,
        puzzle.pieces_count AS lending_pieces_count,
        -- Puzzle report fields (NULL for lending notifications)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL for lending notifications)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL for lending notifications)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    INNER JOIN lent_puzzle_transfer lpt ON notification.target_transfer_id = lpt.id
    LEFT JOIN lent_puzzle lp ON lpt.lent_puzzle_id = lp.id
    LEFT JOIN puzzle ON COALESCE(lpt.puzzle_id, lp.puzzle_id) = puzzle.id
    LEFT JOIN manufacturer ON puzzle.manufacturer_id = manufacturer.id
    LEFT JOIN player from_player ON lpt.from_player_id = from_player.id
    LEFT JOIN player to_player ON lpt.to_player_id = to_player.id
    LEFT JOIN player owner_player ON COALESCE(lpt.owner_player_id, lp.owner_player_id) = owner_player.id
    LEFT JOIN player lending_person ON lending_person.id = CASE
        WHEN notification.type IN ('PuzzleLentToYou', 'PuzzleTakenBack') THEN owner_player.id
        WHEN notification.type IN ('PuzzleBorrowedFromYou', 'PuzzlePassedFromYou') THEN to_player.id
        ELSE from_player.id
    END
    WHERE notification.target_transfer_id IS NOT NULL

    UNION ALL

    -- Puzzle change request notifications
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        -- Puzzle solving fields (NULL)
        NULL::uuid AS target_player_id,
        NULL::varchar AS target_player_name,
        NULL::varchar AS target_player_code,
        NULL::varchar AS target_player_country,
        NULL::varchar AS target_player_avatar,
        NULL::boolean AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle change request fields
        pcr.id AS change_request_id,
        puzzle.id AS change_request_puzzle_id,
        puzzle.name AS change_request_puzzle_name,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS change_request_puzzle_image,
        pcr.rejection_reason AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL for change request notifications)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL for change request notifications)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    INNER JOIN puzzle_change_request pcr ON notification.target_change_request_id = pcr.id
    INNER JOIN puzzle ON pcr.puzzle_id = puzzle.id
    WHERE notification.target_change_request_id IS NOT NULL

    UNION ALL

    -- Puzzle merge request notifications
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        -- Puzzle solving fields (NULL)
        NULL::uuid AS target_player_id,
        NULL::varchar AS target_player_name,
        NULL::varchar AS target_player_code,
        NULL::varchar AS target_player_country,
        NULL::varchar AS target_player_avatar,
        NULL::boolean AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle merge request fields
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        pmr.id AS merge_request_id,
        source_puzzle.id AS merge_request_puzzle_id,
        source_puzzle.name AS merge_request_puzzle_name,
        CASE WHEN source_puzzle.hide_image_until IS NOT NULL AND source_puzzle.hide_image_until > :now::timestamp THEN NULL ELSE source_puzzle.image END AS merge_request_puzzle_image,
        pmr.rejection_reason AS merge_request_rejection_reason,
        -- Rating notification fields (NULL for merge request notifications)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL for merge request notifications)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    INNER JOIN puzzle_merge_request pmr ON notification.target_merge_request_id = pmr.id
    INNER JOIN puzzle source_puzzle ON pmr.source_puzzle_id = source_puzzle.id
    WHERE notification.target_merge_request_id IS NOT NULL

    UNION ALL

    -- Transaction rating notifications
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        -- Puzzle solving fields (NULL)
        -- Who the row shows: the other side of the deal, named either way (bilateral history)
        rated_person.id AS target_player_id,
        rated_person.name AS target_player_name,
        rated_person.code AS target_player_code,
        rated_person.country AS target_player_country,
        rated_person.avatar AS target_player_avatar,
        {$this->privateProfileAccess->sqlIsPrivate('rated_person')} AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields
        ssi.id AS sold_swapped_item_id,
        -- A whole box by its name; no picture, its first puzzle can be one that is kept secret
        COALESCE(ssi.box_name, puzzle.name) AS rating_puzzle_name,
        CASE WHEN ssi.box_name IS NOT NULL OR puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS rating_puzzle_image,
        CASE
            WHEN ssi.seller_id = notification.player_id THEN COALESCE(NULLIF(BTRIM(buyer.name), ''), '#' || UPPER(buyer.code))
            ELSE COALESCE(NULLIF(BTRIM(seller.name), ''), '#' || UPPER(seller.code))
        END AS rating_other_player_name,
        CASE
            WHEN ssi.seller_id = notification.player_id THEN buyer.id
            ELSE seller.id
        END AS rating_other_player_id,
        -- Conversation request fields (NULL for rating notifications)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    INNER JOIN sold_swapped_item ssi ON notification.target_sold_swapped_item_id = ssi.id
    INNER JOIN puzzle ON ssi.puzzle_id = puzzle.id
    INNER JOIN player seller ON ssi.seller_id = seller.id
    LEFT JOIN player buyer ON ssi.buyer_player_id = buyer.id
    LEFT JOIN player rated_person ON rated_person.id = CASE WHEN ssi.seller_id = notification.player_id THEN buyer.id ELSE seller.id END
    WHERE notification.target_sold_swapped_item_id IS NOT NULL

    UNION ALL

    -- Conversation request notifications
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        -- Puzzle solving fields (NULL)
        -- Who the row shows: the one who writes, named either way
        initiator.id AS target_player_id,
        initiator.name AS target_player_name,
        initiator.code AS target_player_code,
        initiator.country AS target_player_country,
        initiator.avatar AS target_player_avatar,
        {$this->privateProfileAccess->sqlIsPrivate('initiator')} AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields
        conv.id AS conversation_id,
        initiator.id AS conversation_initiator_id,
        COALESCE(NULLIF(BTRIM(initiator.name), ''), '#' || UPPER(initiator.code)) AS conversation_initiator_name,
        initiator.avatar AS conversation_initiator_avatar,
        (conv.sell_swap_list_item_id IS NOT NULL) AS conversation_is_marketplace,
        COALESCE(conv.box_name, conv_puzzle.name) AS conversation_puzzle_name,
        CASE WHEN conv.box_name IS NOT NULL OR conv_puzzle.hide_image_until > :now::timestamp THEN NULL ELSE conv_puzzle.image END AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    INNER JOIN conversation conv ON notification.target_conversation_id = conv.id
    INNER JOIN player initiator ON conv.initiator_id = initiator.id
    LEFT JOIN puzzle conv_puzzle ON conv.puzzle_id = conv_puzzle.id
    WHERE notification.target_conversation_id IS NOT NULL
        {$initiatorNotHidden}

    UNION ALL

    -- Community moderator role notifications (no target entity)
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        -- Puzzle solving fields (NULL)
        NULL::uuid AS target_player_id,
        NULL::varchar AS target_player_name,
        NULL::varchar AS target_player_code,
        NULL::varchar AS target_player_country,
        NULL::varchar AS target_player_avatar,
        NULL::boolean AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    -- … and the one about the reader's unlisted puzzles: it has no target either, and nothing of them is read here
    -- … the one about their running stopwatch or one they are invited to, which withStopwatch() adds, offers of what they wish for (withWishlistOffers())
    -- and their own result a year ago (withYearAgo())
    WHERE notification.type IN ('ModeratorRoleGranted', 'ModeratorRoleRevoked', 'ModeratorInvitationReceived', 'UnlistedPuzzlesFound', 'StopwatchStillRunning', 'StopwatchTogether', 'WishlistOffers', 'MonthReady', 'YearAgo')

    UNION ALL

    -- Suggested changes of a box (docs/features/multi-box/README.md "part 8"): the box as it is called now, its old name
    -- without an address once it is undone
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        -- Puzzle solving fields (NULL)
        NULL::uuid AS target_player_id,
        NULL::varchar AS target_player_name,
        NULL::varchar AS target_player_code,
        NULL::varchar AS target_player_country,
        NULL::varchar AS target_player_avatar,
        NULL::boolean AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        json_build_object(
            'boxId', puzzle_box.id,
            'name', COALESCE(puzzle_box.name, box_change.box_name),
            'reason', box_change.rejection_reason,
            'boxGone', box_change.outdated_reason = 'box_gone',
            'wentIn', box_change.went_in
        ) AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    INNER JOIN puzzle_box_change_request box_change ON notification.target_box_change_request_id = box_change.id
    LEFT JOIN puzzle_box ON puzzle_box.id = box_change.puzzle_box_id
    WHERE notification.target_box_change_request_id IS NOT NULL

    UNION ALL

    -- Answers to "Same box" (docs/features/multi-box/README.md "What whoever suggested it hears"): the card's puzzles and the
    -- box most of them are in, both as they are now. A box whose page shows nothing has no name either (GetPuzzleBoxes)
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        -- Puzzle solving fields (NULL)
        NULL::uuid AS target_player_id,
        NULL::varchar AS target_player_name,
        NULL::varchar AS target_player_code,
        NULL::varchar AS target_player_country,
        NULL::varchar AS target_player_avatar,
        NULL::boolean AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        json_build_object(
            'boxId', CASE WHEN one_box.is_shown THEN one_box.id END,
            'boxName', CASE WHEN one_box.is_shown THEN one_box.name END,
            'someLeftOut', COALESCE(one_box.held < on_card.puzzles_count, false),
            'puzzleId', on_card.shown_ids[1],
            'puzzleName', on_card.shown_names[1],
            'puzzlesCount', on_card.puzzles_count
        ) AS box_suggestion
    FROM page notification
    INNER JOIN puzzle_box_suggestion suggestion ON notification.target_box_suggestion_id = suggestion.id
    CROSS JOIN LATERAL (
        SELECT
            COALESCE(array_agg(now_puzzle.id), '{}') AS puzzle_ids,
            count(DISTINCT now_puzzle.id) AS puzzles_count,
            array_agg(now_puzzle.id ORDER BY member.place) FILTER (WHERE NOT {$suggestedIsHidden}) AS shown_ids,
            array_agg(now_puzzle.name ORDER BY member.place) FILTER (WHERE NOT {$suggestedIsHidden}) AS shown_names
        FROM jsonb_array_elements_text(suggestion.puzzle_ids) WITH ORDINALITY AS member(id, place)
        -- One merged since is the puzzle it was merged into (GetCurrentPuzzleIds)
        LEFT JOIN puzzle_redirect merged ON merged.old_puzzle_id = member.id::uuid AND NOT EXISTS (SELECT 1 FROM puzzle old WHERE old.id = merged.old_puzzle_id)
        INNER JOIN puzzle now_puzzle ON now_puzzle.id = COALESCE(merged.survivor_puzzle_id, member.id::uuid)
    ) on_card
    LEFT JOIN LATERAL (
        SELECT
            puzzle_box.id,
            puzzle_box.name,
            count(*) AS held,
            (SELECT count(*) FROM puzzle_box_item inside INNER JOIN puzzle inside_puzzle ON inside_puzzle.id = inside.puzzle_id
                WHERE inside.puzzle_box_id = puzzle_box.id AND inside_puzzle.approved AND NOT {$insideIsHidden}) > 1 AS is_shown
        FROM puzzle_box_item held_item
        INNER JOIN puzzle_box ON puzzle_box.id = held_item.puzzle_box_id
        WHERE notification.type = 'PuzzleBoxSuggestionConfirmed' AND held_item.puzzle_id = ANY(on_card.puzzle_ids)
        GROUP BY puzzle_box.id
        ORDER BY count(*) DESC, puzzle_box.confirmed_at
        LIMIT 1
    ) one_box ON true
    WHERE notification.target_box_suggestion_id IS NOT NULL

    UNION ALL

    -- A hidden result whose release was refused (docs/features/hidden-results.md): the target is the waiting row - its
    -- puzzle is named; the row goes once it is shown, fixed or deleted, and the notification with it (ON DELETE CASCADE)
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        -- Puzzle solving fields (NULL)
        NULL::uuid AS target_player_id,
        NULL::varchar AS target_player_name,
        NULL::varchar AS target_player_code,
        NULL::varchar AS target_player_country,
        NULL::varchar AS target_player_avatar,
        NULL::boolean AS target_player_is_private,
        puzzle.id AS puzzle_id,
        puzzle.name AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        manufacturer.name AS manufacturer_name,
        puzzle.pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    INNER JOIN hidden_result ON hidden_result.id = notification.target_hidden_result_id
    INNER JOIN puzzle ON puzzle.id = hidden_result.puzzle_id
    LEFT JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
    WHERE notification.type = 'HiddenResultNeedsAttention'

    UNION ALL

    -- Official results of a round the player has a result in were published: the target is the round
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        -- Puzzle solving fields (NULL)
        NULL::uuid AS target_player_id,
        NULL::varchar AS target_player_name,
        NULL::varchar AS target_player_code,
        NULL::varchar AS target_player_country,
        NULL::varchar AS target_player_avatar,
        NULL::boolean AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields
        competition_round.id AS round_id,
        competition_round.name AS round_name,
        competition_round.generated_name AS round_generated_name,
        competition_round.slug AS round_slug,
        competition.name AS round_competition_name,
        competition.slug AS round_competition_slug,
        competition_series.slug AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    INNER JOIN competition_round ON competition_round.id = notification.target_competition_round_id
    INNER JOIN competition ON competition.id = competition_round.competition_id
    LEFT JOIN competition_series ON competition_series.id = competition.series_id
    WHERE notification.target_competition_round_id IS NOT NULL
        AND notification.type NOT IN ('TeammateLeft', 'SpotGiven', 'NamedAsTeammate', 'WholeTeamCancelled', 'WholeTeamHandedOver', 'RoundStartsSoon', 'EventTomorrow', 'EventChanged')

    UNION ALL

    -- A pair/team was named or renamed: the target is the team, the player shown is whoever did it
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        -- Puzzle solving fields (NULL)
        actor.id AS target_player_id,
        actor.name AS target_player_name,
        actor.code AS target_player_code,
        actor.country AS target_player_country,
        actor.avatar AS target_player_avatar,
        false AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        notification.target_puzzling_team_id::varchar AS team_id,
        puzzling_team.name AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    INNER JOIN puzzling_team ON puzzling_team.id = notification.target_puzzling_team_id
    INNER JOIN player actor ON actor.id = notification.actor_player_id
    WHERE notification.target_puzzling_team_id IS NOT NULL
        {$actorNotHidden}

    UNION ALL

    -- "This guest of mine is you": asked (shown to whoever was asked) and agreed to (shown to whoever asked)
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        -- Puzzle solving fields (NULL)
        actor.id AS target_player_id,
        actor.name AS target_player_name,
        actor.code AS target_player_code,
        actor.country AS target_player_country,
        actor.avatar AS target_player_avatar,
        false AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        guest_link_request.id AS guest_link_request_id,
        guest_link_request.guest_name AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    INNER JOIN guest_link_request ON guest_link_request.id = notification.target_guest_link_request_id
    INNER JOIN player actor ON actor.id = notification.actor_player_id
    WHERE notification.target_guest_link_request_id IS NOT NULL
        {$actorNotHidden}

    UNION ALL

    -- "I'd like to puzzle with you" on the player's partner finder listing: the player shown is who asks - named even
    -- when private (sending was their consent, docs/features/partner-finder.md D6), linked only when the reader may see them
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        -- Who asks
        actor.id AS target_player_id,
        actor.name AS target_player_name,
        actor.code AS target_player_code,
        actor.country AS target_player_country,
        -- A private player is named (they asked / named the reader), never shown by their picture
        CASE WHEN {$actorIsPrivate} THEN NULL ELSE actor.avatar END AS target_player_avatar,
        {$actorIsPrivate} AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields
        partner_request.id AS partner_request_id,
        partner_request.kind AS partner_request_kind,
        partner_request.note AS partner_request_note,
        (partner_request.replied_at IS NOT NULL) AS partner_request_replied,
        competition.name AS partner_competition_name,
        competition.slug AS partner_competition_slug,
        competition_series.slug AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    INNER JOIN partner_request ON partner_request.id = notification.target_partner_request_id
    INNER JOIN partner_listing ON partner_listing.id = partner_request.listing_id
    INNER JOIN competition ON competition.id = partner_listing.competition_id
    LEFT JOIN competition_series ON competition_series.id = competition.series_id
    INNER JOIN player actor ON actor.id = notification.actor_player_id
    WHERE notification.target_partner_request_id IS NOT NULL
        {$actorNotHidden}

    UNION ALL

    -- "Teamed up with you" (PartnerTeamedUp) and "added you to their group" (PartnerGroupMember): the actor's partner
    -- finder listing names the reader - the player shown is the actor, linked only when the reader may see them;
    -- partner_reader_listed = the reader still has an open listing at the event (then the text offers closing it)
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        -- Who teamed up / grouped with the reader
        actor.id AS target_player_id,
        actor.name AS target_player_name,
        actor.code AS target_player_code,
        actor.country AS target_player_country,
        -- A private player is named (they asked / named the reader), never shown by their picture
        CASE WHEN {$actorIsPrivate} THEN NULL ELSE actor.avatar END AS target_player_avatar,
        {$actorIsPrivate} AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        competition.name AS partner_competition_name,
        competition.slug AS partner_competition_slug,
        competition_series.slug AS partner_series_slug,
        EXISTS (
            SELECT 1 FROM partner_listing reader_listing
            WHERE reader_listing.competition_id = partner_listing.competition_id
                AND reader_listing.player_id = notification.player_id
                AND reader_listing.closed_at IS NULL
        ) AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    INNER JOIN partner_listing ON partner_listing.id = notification.target_partner_listing_id
    INNER JOIN competition ON competition.id = partner_listing.competition_id
    LEFT JOIN competition_series ON competition_series.id = competition.series_id
    INNER JOIN player actor ON actor.id = notification.actor_player_id
    WHERE notification.target_partner_listing_id IS NOT NULL
        {$actorNotHidden}

    UNION ALL

    -- "Could I borrow these?" (docs/features/wishlist-availability.md): asked of the reader (actor = who asks - named
    -- even when private, asking was their consent), answered or expired for the reader (actor = the owner, shown like
    -- anybody else); the player shown is the actor, linked only when the reader may see them. An organization's ask
    -- (organization-collections.md O13) names the organization to the asker, never who on its team answered
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        CASE WHEN {$asClub} THEN NULL ELSE actor.id END AS target_player_id,
        CASE WHEN {$asClub} THEN club.name WHEN notification.type <> 'BorrowRequested' AND {$actorIsPrivate} THEN NULL ELSE actor.name END AS target_player_name,
        CASE WHEN {$asClub} THEN NULL ELSE actor.code END AS target_player_code,
        CASE WHEN {$asClub} THEN NULL ELSE actor.country END AS target_player_country,
        CASE WHEN {$asClub} OR {$actorIsPrivate} THEN NULL ELSE actor.avatar END AS target_player_avatar,
        CASE WHEN {$asClub} THEN false ELSE {$actorIsPrivate} END AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields
        borrow_request.id AS borrow_request_id,
        (CASE WHEN {$toLibrarian}
            THEN (SELECT GREATEST(COUNT(item.id), 1) FROM borrow_request_item item WHERE item.request_id = borrow_request.id AND {$isForLibrarian})
            ELSE (SELECT COUNT(item.id) FROM borrow_request_item item WHERE item.request_id = borrow_request.id)
        END)::int AS borrow_items_total,
        club.name AS borrow_organization_name,
        (SELECT COUNT(item.id) FROM borrow_request_item item WHERE item.request_id = borrow_request.id AND item.status IN ('yes', 'lent'))::int AS borrow_items_yes,
        -- An organization's ask that waits for nobody any more: somebody else on the team answered (O25) - for a librarian, theirs
        (borrow_request.organization_id IS NOT NULL AND notification.type = 'BorrowRequested'
            AND NOT EXISTS (SELECT 1 FROM borrow_request_item item WHERE item.request_id = borrow_request.id AND item.status = 'waiting' AND (NOT {$toLibrarian} OR {$isForLibrarian}))) AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    INNER JOIN borrow_request ON borrow_request.id = notification.target_borrow_request_id
    LEFT JOIN organization club ON club.id = borrow_request.organization_id
    LEFT JOIN player actor ON actor.id = notification.actor_player_id
    WHERE notification.target_borrow_request_id IS NOT NULL
        AND (actor.id IS NOT NULL OR club.id IS NOT NULL)
        {$actorNotHidden}

    UNION ALL

    -- "Could I have these?" (docs/features/marketplace/12-listing-requests.md): asked of the reader (actor = the buyer -
    -- named even when private, asking was their consent), answered, expired or gone for the reader (actor = the seller,
    -- shown like anybody else); the player shown is the actor, linked only when the reader may see them
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        actor.id AS target_player_id,
        CASE WHEN notification.type <> 'ListingRequested' AND {$actorIsPrivate} THEN NULL ELSE actor.name END AS target_player_name,
        actor.code AS target_player_code,
        actor.country AS target_player_country,
        CASE WHEN {$actorIsPrivate} THEN NULL ELSE actor.avatar END AS target_player_avatar,
        {$actorIsPrivate} AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields: listing_items_yes = the agreed listings (yes, sold), for ListingRequestUnavailable the
        -- listings that became unavailable
        listing_request.id AS listing_request_id,
        (SELECT COUNT(item.id) FROM listing_request_item item WHERE item.request_id = listing_request.id)::int AS listing_items_total,
        (
            SELECT COUNT(item.id) FROM listing_request_item item
            WHERE item.request_id = listing_request.id
                AND CASE WHEN notification.type = 'ListingRequestUnavailable' THEN item.status = 'unavailable' ELSE item.status IN ('yes', 'sold') END
        )::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    INNER JOIN listing_request ON listing_request.id = notification.target_listing_request_id
    INNER JOIN player actor ON actor.id = notification.actor_player_id
    WHERE notification.target_listing_request_id IS NOT NULL
        {$actorNotHidden}
    UNION ALL

    -- "Your import is done" (docs/features/data-import/adding.md "Telling the player"): one per finished "Add" of the
    -- reader's own spreadsheet import - and "we took back N results" after an admin's Undo of it. No other player is in
    -- either (the admin is not named), so nothing of it can be hidden. And "<importer> added N results with you from a
    -- spreadsheet" (docs/features/data-import/people.md): the same batch, read by a registered partner - the actor is
    -- the importing player, hidden with the page's own rule (notHidden()), the count is the reader's own
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        actor.id AS target_player_id,
        CASE WHEN {$actorIsPrivate} THEN NULL ELSE actor.name END AS target_player_name,
        actor.code AS target_player_code,
        CASE WHEN {$actorIsPrivate} THEN NULL ELSE actor.country END AS target_player_country,
        CASE WHEN {$actorIsPrivate} THEN NULL ELSE actor.avatar END AS target_player_avatar,
        {$actorIsPrivate} AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields
        -- A partner is told nothing of the import itself: not its id, not its file's name
        CASE WHEN notification.type = 'ImportResultsAddedWithYou' THEN NULL ELSE data_import.id END AS import_id,
        CASE WHEN notification.type = 'ImportResultsAddedWithYou' THEN NULL ELSE data_import.file_name END AS import_file_name,
        CASE
            WHEN notification.type = 'ImportResultsAddedWithYou'
                -- The day's count: one notification per importing player, partner and day
                THEN COALESCE((SELECT daily.results FROM data_import_daily_count daily WHERE daily.notification_id = notification.id), 0)
            ELSE import_batch.rows_added
        END AS import_rows_added,
        import_batch.rows_already_yours AS import_rows_already_yours,
        (import_batch.rows_refused + import_batch.rows_failed) AS import_rows_not_added,
        import_undo.results_deleted AS import_results_taken_back,
        import_undo.reason AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    LEFT JOIN data_import_batch import_batch ON import_batch.id = notification.target_data_import_batch_id
    LEFT JOIN data_import_undo import_undo ON import_undo.id = notification.target_data_import_undo_id
    INNER JOIN data_import ON data_import.id = COALESCE(import_batch.import_id, import_undo.import_id)
    -- Only the partner's notification names anybody: the player's own "your import is done" has no actor
    LEFT JOIN player actor ON actor.id = notification.actor_player_id AND notification.type = 'ImportResultsAddedWithYou'
    WHERE notification.target_data_import_batch_id IS NOT NULL
        OR notification.target_data_import_undo_id IS NOT NULL

    UNION ALL

    -- Participant linking (docs/features/competitions-management/participant-linking.md §9.2): an organiser's "people are
    -- waiting for you to confirm", a claimant's approved / not confirmed (target = the request) and "you are on the
    -- participant list" (target = the participant). Nobody but the reader is named - the participant's name is the
    -- organiser's record of the event, a decline names no who - so nothing of it can be hidden or masked.
    -- participant_link_not_me: "Not me" is offered while the organiser's link of the reader stands (§6.6)
    -- CompetitionJoinInvited (docs/features/online-competitions/join-link.md D5, target = the member row the reader was
    -- picked for): the player shown is who picked - named even when private (picking was their consent, like the partner
    -- finder's request), never by their picture; hidden by notHidden() when the reader blocks them
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        actor.id AS target_player_id,
        actor.name AS target_player_name,
        actor.code AS target_player_code,
        actor.country AS target_player_country,
        NULL::varchar AS target_player_avatar,
        CASE WHEN actor.id IS NULL THEN NULL ELSE {$actorIsPrivate} END AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- TeammateLeft, SpotGiven, NamedAsTeammate, WholeTeam…, reminders: the round, when it is a single one - whether it is a pair or a
        -- team, and whether one person registers the whole one (on partner_reader_listed)
        about_round.id AS round_id,
        about_round.name AS round_name,
        about_round.generated_name AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        CASE about_round.category WHEN 'duo' THEN 'pair' WHEN 'team' THEN 'team' END AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        about_round.registers_whole_teams AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields
        competition.id AS participant_link_competition_id,
        competition.name AS participant_link_competition_name,
        competition.slug AS participant_link_competition_slug,
        competition_series.slug AS participant_link_series_slug,
        competition_participant.id AS participant_link_participant_id,
        -- Who left is not named across a block, either way, nor once their account is deleted; their public name otherwise (withPublicName())
        CASE WHEN about_round.registers_whole_teams AND competition_participant.name = '' THEN NULL WHEN notification.type IN ('TeammateLeft', 'WholeTeamCancelled', 'WholeTeamHandedOver') AND EXISTS (
            SELECT 1 FROM user_block between_them
            WHERE (between_them.blocker_id = notification.player_id AND between_them.blocked_id = notification.actor_player_id)
                OR (between_them.blocker_id = notification.actor_player_id AND between_them.blocked_id = notification.player_id)
        ) THEN NULL WHEN notification.type IN ('TeammateLeft', 'NamedAsTeammate', 'WholeTeamCancelled', 'WholeTeamHandedOver') AND competition_participant.name_hidden_at IS NOT NULL THEN ''
        ELSE competition_participant.name END AS participant_link_participant_name,
        (
            notification.type = 'ParticipantListedYou'
            AND competition_participant.player_id = notification.player_id
            AND competition_participant.deleted_at IS NULL
            AND competition_participant.source <> 'self_joined'
            AND (competition_participant.connected_via IS NULL OR competition_participant.connected_via IN ('organiser', 'import'))
        ) AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    LEFT JOIN participant_link_request ON participant_link_request.id = notification.target_participant_link_request_id
    INNER JOIN competition_participant ON competition_participant.id = COALESCE(participant_link_request.participant_id, notification.target_competition_participant_id)
    INNER JOIN competition ON competition.id = competition_participant.competition_id
    LEFT JOIN competition_series ON competition_series.id = competition.series_id
    LEFT JOIN player actor ON actor.id = notification.actor_player_id AND notification.type = 'CompetitionJoinInvited'
    LEFT JOIN competition_round about_round ON about_round.id = notification.target_competition_round_id AND notification.type IN ('TeammateLeft', 'SpotGiven', 'NamedAsTeammate', 'WholeTeamCancelled', 'WholeTeamHandedOver', 'RoundStartsSoon', 'EventTomorrow')
    WHERE notification.target_participant_link_request_id IS NOT NULL
        OR notification.target_competition_participant_id IS NOT NULL

    UNION ALL

    -- New Community photos at an event the reader organises (docs/features/galleries.md §4.8): target = the event, no
    -- actor - nobody is named, so nothing of it can be hidden or masked
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        NULL::uuid AS target_player_id,
        NULL::varchar AS target_player_name,
        NULL::varchar AS target_player_code,
        NULL::varchar AS target_player_country,
        NULL::varchar AS target_player_avatar,
        NULL::boolean AS target_player_is_private,
        NULL::uuid AS puzzle_id,
        NULL::varchar AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        NULL::varchar AS manufacturer_name,
        NULL::int AS pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        NULL::varchar AS puzzle_image,
        NULL::numeric AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields: the event (its id, name and address) - read by the event's Community photos
        -- notification too (PlayerNotification::isEventCommunityPhotosNotification())
        competition.id AS participant_link_competition_id,
        competition.name AS participant_link_competition_name,
        competition.slug AS participant_link_competition_slug,
        competition_series.slug AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        false AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        NULL::int AS comment_count,
        NULL::uuid AS comment_named_player_id,
        NULL::varchar AS comment_named_player_name,
        NULL::varchar AS comment_named_player_code,
        NULL::varchar AS comment_named_player_avatar,
        NULL::varchar AS comment_named_player_country,
        NULL::text AS comment_text,
        NULL::uuid AS comment_newest_id,
        NULL::uuid AS qa_entry_id,
        NULL::uuid AS qa_question_id,
        NULL::boolean AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    INNER JOIN competition ON competition.id = notification.target_competition_id
    LEFT JOIN competition_series ON competition_series.id = competition.series_id
    WHERE notification.target_competition_id IS NOT NULL
    UNION ALL

    -- Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Notifications"): target = the question (asked, answered)
    -- or the answer (helpful); no actor - the named person is read now (qa_named), never blocked either way
    SELECT
        notification.id AS notification_id,
        notification.notified_at,
        notification.read_at,
        notification.type AS notification_type,
        NULL::uuid AS target_player_id,
        NULL::varchar AS target_player_name,
        NULL::varchar AS target_player_code,
        NULL::varchar AS target_player_country,
        NULL::varchar AS target_player_avatar,
        NULL::boolean AS target_player_is_private,
        puzzle.id AS puzzle_id,
        puzzle.name AS puzzle_name,
        NULL::boolean AS puzzle_is_secret,
        manufacturer.name AS manufacturer_name,
        puzzle.pieces_count,
        NULL::int AS time,
        NULL::int AS pieces_placed,
        NULL::int AS finished_later_seconds,
        NULL::boolean AS first_attempt,
        NULL::boolean AS unboxed,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
        NULL::varchar AS team_id,
        NULL::varchar AS team_name,
        NULL::uuid AS guest_link_request_id,
        NULL::varchar AS guest_link_guest_name,
        NULL::json AS players,
        -- Lending fields (NULL)
        NULL::uuid AS transfer_id,
        NULL::varchar AS transfer_type,
        NULL::uuid AS from_player_id,
        NULL::varchar AS from_player_name,
        NULL::varchar AS from_player_avatar,
        NULL::uuid AS to_player_id,
        NULL::varchar AS to_player_name,
        NULL::varchar AS to_player_avatar,
        NULL::uuid AS owner_player_id,
        NULL::varchar AS owner_player_name,
        NULL::uuid AS lending_puzzle_id,
        NULL::varchar AS lending_puzzle_name,
        NULL::varchar AS lending_puzzle_image,
        NULL::numeric AS lending_puzzle_image_ratio,
        NULL::varchar AS lending_manufacturer_name,
        NULL::int AS lending_pieces_count,
        -- Puzzle report fields (NULL)
        NULL::uuid AS change_request_id,
        NULL::uuid AS change_request_puzzle_id,
        NULL::varchar AS change_request_puzzle_name,
        NULL::varchar AS change_request_puzzle_image,
        NULL::varchar AS change_request_rejection_reason,
        NULL::uuid AS merge_request_id,
        NULL::uuid AS merge_request_puzzle_id,
        NULL::varchar AS merge_request_puzzle_name,
        NULL::varchar AS merge_request_puzzle_image,
        NULL::varchar AS merge_request_rejection_reason,
        -- Rating notification fields (NULL)
        NULL::uuid AS sold_swapped_item_id,
        NULL::varchar AS rating_puzzle_name,
        NULL::varchar AS rating_puzzle_image,
        NULL::varchar AS rating_other_player_name,
        NULL::uuid AS rating_other_player_id,
        -- Conversation request fields (NULL)
        NULL::uuid AS conversation_id,
        NULL::uuid AS conversation_initiator_id,
        NULL::varchar AS conversation_initiator_name,
        NULL::varchar AS conversation_initiator_avatar,
        NULL::boolean AS conversation_is_marketplace,
        NULL::varchar AS conversation_puzzle_name,
        NULL::varchar AS conversation_puzzle_image,
        -- Official results fields (NULL)
        NULL::uuid AS round_id,
        NULL::varchar AS round_name,
        NULL::jsonb AS round_generated_name,
        NULL::varchar AS round_slug,
        NULL::varchar AS round_competition_name,
        NULL::varchar AS round_competition_slug,
        NULL::varchar AS round_series_slug,
        -- Partner finder request fields (NULL)
        NULL::uuid AS partner_request_id,
        NULL::varchar AS partner_request_kind,
        NULL::varchar AS partner_request_note,
        NULL::boolean AS partner_request_replied,
        NULL::varchar AS partner_competition_name,
        NULL::varchar AS partner_competition_slug,
        NULL::varchar AS partner_series_slug,
        NULL::boolean AS partner_reader_listed,
        -- Borrow request fields (NULL)
        NULL::uuid AS borrow_request_id,
        NULL::int AS borrow_items_total,
        NULL::varchar AS borrow_organization_name,
        NULL::int AS borrow_items_yes,
        NULL::boolean AS borrow_is_settled,
        -- Listing request fields (NULL)
        NULL::uuid AS listing_request_id,
        NULL::int AS listing_items_total,
        NULL::int AS listing_items_yes,
        -- Spreadsheet import fields (NULL)
        NULL::uuid AS import_id,
        NULL::varchar AS import_file_name,
        NULL::int AS import_rows_added,
        NULL::int AS import_rows_already_yours,
        NULL::int AS import_rows_not_added,
        NULL::int AS import_results_taken_back,
        NULL::varchar AS import_taken_back_reason,
        -- Participant link fields (NULL)
        NULL::uuid AS participant_link_competition_id,
        NULL::varchar AS participant_link_competition_name,
        NULL::varchar AS participant_link_competition_slug,
        NULL::varchar AS participant_link_series_slug,
        NULL::uuid AS participant_link_participant_id,
        NULL::varchar AS participant_link_participant_name,
        NULL::boolean AS participant_link_not_me,
        -- Reactions and "faster than you" fields (NULL)
        NULL::int AS reaction_applause,
        NULL::uuid AS reaction_named_player_id,
        NULL::varchar AS reaction_named_player_name,
        NULL::varchar AS reaction_named_player_code,
        NULL::varchar AS reaction_named_player_avatar,
        NULL::varchar AS reaction_named_player_country,
        NULL::int AS faster_your_seconds,
        NULL::timestamp AS result_tracked_at,
        NULL::uuid AS result_time_id,
        -- Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Notifications") reuses the comment fields: how many
        -- other people answered (PuzzleQuestionAnswered), the person the row names - the asker (asked: public by their
        -- OWN setting, the push reveals nobody; helpful) or the newest answer's own author (answered) - and the text of
        -- the question / the newest answer / the answer marked
        CASE WHEN notification.type = 'PuzzleQuestionAnswered' THEN (
            SELECT COUNT(DISTINCT qa_ans.player_id) FROM puzzle_qa_entry qa_ans WHERE {$qaAnswersForReader}
        ) END AS comment_count,
        qa_named.named_id AS comment_named_player_id,
        qa_named.named_name AS comment_named_player_name,
        qa_named.named_code AS comment_named_player_code,
        qa_named.named_avatar AS comment_named_player_avatar,
        qa_named.named_country AS comment_named_player_country,
        CASE WHEN notification.type = 'PuzzleQuestionAnswered' THEN qa_named.content ELSE qa_target.content END AS comment_text,
        NULL::uuid AS comment_newest_id,
        qa_target.id AS qa_entry_id,
        qa_question.id AS qa_question_id,
        -- PuzzleQuestionAsked: the question still needs help (D-card-retire) - else the row says it "has answers"
        (notification.type = 'PuzzleQuestionAsked' AND NOT EXISTS (
            SELECT 1 FROM puzzle_qa_entry qa_marked
                INNER JOIN puzzle_qa_helpful qa_h ON qa_h.entry_id = qa_marked.id AND qa_h.player_id = qa_question.player_id
            WHERE qa_marked.question_id = qa_question.id AND qa_marked.deleted_at IS NULL
        ) AND (SELECT COUNT(qa_ans.id) FROM puzzle_qa_entry qa_ans WHERE qa_ans.question_id = qa_question.id AND {$qaAnswerShownToReader}) < {$qaRetiredAt}) AS qa_needs_help,
        NULL::json AS box_change,
        NULL::json AS box_suggestion
    FROM page notification
    INNER JOIN puzzle_qa_entry qa_target ON qa_target.id = notification.target_puzzle_qa_entry_id
    INNER JOIN puzzle_qa_entry qa_question ON qa_question.id = COALESCE(qa_target.question_id, qa_target.id)
    INNER JOIN puzzle ON puzzle.id = qa_question.puzzle_id
    INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
    LEFT JOIN LATERAL (
        SELECT
            qa_person.content,
            CASE WHEN {$qaPersonHidden} THEN NULL ELSE qa_player.id END AS named_id,
            CASE WHEN {$qaPersonHidden} THEN NULL ELSE qa_player.name END AS named_name,
            CASE WHEN {$qaPersonHidden} THEN NULL ELSE qa_player.code END AS named_code,
            CASE WHEN {$qaPersonHidden} THEN NULL ELSE qa_player.avatar END AS named_avatar,
            CASE WHEN {$qaPersonHidden} THEN NULL ELSE qa_player.country END AS named_country
        FROM puzzle_qa_entry qa_person
            LEFT JOIN player qa_player ON qa_player.id = qa_person.player_id
        WHERE (notification.type = 'PuzzleQuestionAnswered' AND qa_person.question_id = qa_question.id AND {$qaAnswersForReaderPerson})
            OR (notification.type <> 'PuzzleQuestionAnswered' AND qa_person.id = qa_question.id)
        ORDER BY qa_person.created_at DESC, qa_person.id DESC
        LIMIT 1
    ) qa_named ON true
    WHERE notification.target_puzzle_qa_entry_id IS NOT NULL

) AS combined_notifications
INNER JOIN page ON page.id = combined_notifications.notification_id
-- The order they were picked in: notified_at alone ties (a burst of notifications in one second), and a tie must not move
-- a row past the one more asked for "Show more"
ORDER BY page.position, combined_notifications.notified_at DESC, combined_notifications.notification_id DESC
SQL;

        $parameters = [
            'playerId' => $playerId,
            'limit' => $limit,
            'offset' => $offset,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ];

        if ($notificationId !== null) {
            $parameters['notificationId'] = $notificationId;
        }

        if ($look !== null) {
            $parameters['since'] = self::utc($look->since);
            $parameters['today'] = self::utc($look->today);
            $parameters['week'] = self::utc($look->today->modify('-6 days'));
            $parameters['zone'] = $look->zone->getName();
        }

        if ($foldKey !== null) {
            $parameters['fold'] = $foldKey;
        }

        $data = $this->database
            ->executeQuery($query, $parameters)
            ->fetchAllAssociative();

        return array_map(fn (array $row): PlayerNotification => PlayerNotification::fromDatabaseRow($this->withEventNow($this->withYearAgo($this->withWishlistOffers($this->withStopwatch($this->withReminderFacts($this->withPublicName($row)), $playerId), $playerId), $playerId), $playerId)), $data);
    }

    /**
     * Who left a pair or team, or named the reader as a teammate, by the name the event's public pages show (participant-names-privacy.md;
     * '' from the statement = hidden by the organisers, hidden-names.md): one statement per
     * event of such a line, none for a page without one
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function withPublicName(array $row): array
    {
        $name = $row['participant_link_participant_name'] ?? null;
        $competitionId = $row['participant_link_competition_id'] ?? null;

        if (in_array($row['notification_type'] ?? null, [NotificationType::TeammateLeft->value, NotificationType::NamedAsTeammate->value, NotificationType::WholeTeamCancelled->value, NotificationType::WholeTeamHandedOver->value], true) && is_string($name) && is_string($competitionId)) {
            $row['participant_link_participant_name'] = $this->getPublicParticipantNames->ofEvent($competitionId)->name($name, $name === '');
        }

        return $row;
    }

    /**
     * The time and the table of a reminder as they are now (docs/features/event-reminders.md): one statement per such line
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function withReminderFacts(array $row): array
    {
        $participantId = $row['participant_link_participant_id'] ?? null;

        if (in_array($row['notification_type'] ?? null, [NotificationType::RoundStartsSoon->value, NotificationType::EventTomorrow->value], true) && is_string($participantId)) {
            $row['reminder'] = $this->getEventReminderFacts->of($participantId, is_string($row['round_id'] ?? null) ? $row['round_id'] : null);
        }

        return $row;
    }

    /**
     * What changed at the reader's event and what it is now (docs/features/event-changed.md): one statement per such line
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function withEventNow(array $row, string $playerId): array
    {
        $competitionId = $row['participant_link_competition_id'] ?? null;

        if (($row['notification_type'] ?? null) === NotificationType::EventChanged->value && is_string($competitionId)) {
            $row['event_now'] = $this->getEventsOfPeopleNow->ofPerson($playerId, $competitionId);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function withStopwatch(array $row, string $playerId): array
    {
        if (($row['notification_type'] ?? null) === NotificationType::StopwatchStillRunning->value && is_string($row['notification_id'] ?? null)) {
            $row['stopwatch'] = $this->getForgottenStopwatches->ofNotification($row['notification_id']);
        }

        if (($row['notification_type'] ?? null) === NotificationType::StopwatchTogether->value && is_string($row['notification_id'] ?? null)) {
            $row['stopwatch_invitation'] = $this->getStopwatchInvitations->ofNotification($row['notification_id'], $playerId);
        }

        return $row;
    }

    /**
     * The offers a line "from your wishlist" is about, as they are now (docs/features/quiet-notices.md): one statement per such line
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function withWishlistOffers(array $row, string $playerId): array
    {
        if (($row['notification_type'] ?? null) === NotificationType::WishlistOffers->value && is_string($row['notification_id'] ?? null)) {
            $row['wishlist_offers'] = $this->getToldWishlistOffers->ofNotification($row['notification_id'], $playerId);
        }

        return $row;
    }

    /**
     * The result a line "A year ago today" is about, as it is now (docs/features/quiet-notices.md): one statement per such line
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function withYearAgo(array $row, string $playerId): array
    {
        if (($row['notification_type'] ?? null) === NotificationType::YearAgo->value && is_string($row['notification_id'] ?? null)) {
            $row['year_ago'] = $this->getYearAgoResults->ofNotification($row['notification_id'], $playerId);
        }

        return $row;
    }

    /**
     * The reader's rows, the newest first
     */
    private static function rowsByTime(string $where): string
    {
        return <<<SQL
WITH page AS MATERIALIZED (
    SELECT notification.*, ROW_NUMBER() OVER (ORDER BY notification.notified_at DESC, notification.id DESC) AS position,
        NULL::text AS fold, 1::bigint AS fold_size, 0::bigint AS fold_new, NULL::uuid[] AS fold_ids
    FROM notification
    WHERE notification.player_id = :playerId
        {$where}
    ORDER BY notification.notified_at DESC, notification.id DESC
    LIMIT :limit
    OFFSET :offset
)
SQL;
    }

    /**
     * What a look shows is picked in places, not in rows (docs/features/notifications.md "Folding"): all applause of one
     * heading and month is one place, "was faster than you" too, any other row is its own. So the bell's eight places are
     * eight different things, and "Show more" never cuts a fold in two. The headings are those of
     * NotificationLook::sectionOf(), comments stand first under theirs - under "Earlier", which has no end, first in their
     * month. Above them only a reminder that is new and whose round or event has not started; any other stands by its time. A place brings its FOLD_ROWS newest rows, and how many there are.
     *
     * With `$foldKey` the rows of this one fold, `:limit` from `:offset` on ("Show more" inside it).
     */
    private static function places(string $where, null|string $foldKey): string
    {
        $isNew = self::IS_NEW;
        $aboutYou = NotificationList::AboutYou->sql('notification.type');
        $foldRows = self::FOLD_ROWS;
        // Their round, else the event's first day as the reader counts days. Seen from the look's beginning, so "Show more"
        // goes on in the same order when the round starts in between
        $roundStart = RoundStartSql::start('about_round');
        $startsAt = <<<SQL
COALESCE(
    (SELECT {$roundStart} FROM competition_round about_round WHERE about_round.id = notification.target_competition_round_id),
    (
        SELECT about_event.date_from AT TIME ZONE :zone AT TIME ZONE 'UTC'
        FROM competition_participant listed
        INNER JOIN competition about_event ON about_event.id = listed.competition_id
        WHERE listed.id = notification.target_competition_participant_id
    )
)
SQL;
        $mine = <<<SQL
WITH mine AS MATERIALIZED (
    SELECT row.*,
        -- A reminder still to come, then comments: they stand at the end of their month, or after everything there is
        CASE
            WHEN row.is_ahead THEN 'infinity'::timestamp
            WHEN row.type NOT IN ('ResultComments', 'ResultCommentReplies') THEN row.notified_at
            WHEN row.heading = 4 THEN (date_trunc('month', row.notified_at AT TIME ZONE 'UTC' AT TIME ZONE :zone) + INTERVAL '1 month') AT TIME ZONE :zone AT TIME ZONE 'UTC'
            ELSE row.notified_at + INTERVAL '100 years'
        END AS stands_at,
        CASE
            WHEN row.type NOT IN ('ResultReactions', 'FasterThanYou') THEN NULL
            ELSE CASE row.type WHEN 'ResultReactions' THEN 'applause-' ELSE 'faster-' END
                || CASE row.heading WHEN 0 THEN 'you-' WHEN 3 THEN 'week' ELSE 'earlier-' END
                || CASE WHEN row.heading = 3 THEN '' ELSE to_char(row.notified_at AT TIME ZONE 'UTC' AT TIME ZONE :zone, 'YYYY-MM') END
        END AS fold
    FROM (
        SELECT notification.id, notification.type, notification.notified_at, {$isNew} AS is_new,
            {$isNew} AND CASE
                WHEN notification.type = 'StopwatchStillRunning' THEN true
                WHEN notification.type IN ('RoundStartsSoon', 'EventTomorrow') THEN {$startsAt} > :since::timestamp
                ELSE false
            END AS is_ahead,
            CASE
                WHEN {$aboutYou} AND ({$isNew} OR notification.notified_at >= :today::timestamp) THEN 0
                WHEN {$isNew} THEN 1
                WHEN notification.notified_at >= :today::timestamp THEN 2
                WHEN notification.notified_at >= :week::timestamp THEN 3
                ELSE 4
            END AS heading
        FROM notification
        WHERE notification.player_id = :playerId
            {$where}
    ) row
)
SQL;

        if ($foldKey !== null) {
            return $mine . <<<SQL
, page AS MATERIALIZED (
    SELECT notification.*, 1::bigint AS position, picked.fold, 1::bigint AS fold_size, 0::bigint AS fold_new, NULL::uuid[] AS fold_ids
    FROM (
        SELECT id, fold FROM mine WHERE fold = :fold ORDER BY notified_at DESC, id DESC LIMIT :limit OFFSET :offset
    ) picked
        INNER JOIN notification ON notification.id = picked.id
)
SQL;
        }

        return $mine . <<<SQL
, places AS MATERIALIZED (
    SELECT place.*, ROW_NUMBER() OVER (ORDER BY heading, stands_at DESC, notified_at DESC, newest DESC) AS position
    FROM (
        SELECT * FROM (
            SELECT heading, stands_at, notified_at, id AS newest, NULL::text AS fold, NULL::uuid[] AS ids, 1::bigint AS size, 0::bigint AS new
            FROM mine
            WHERE fold IS NULL
            UNION ALL
            SELECT heading, MAX(notified_at), MAX(notified_at), (ARRAY_AGG(id ORDER BY notified_at DESC, id DESC))[1], fold,
                ARRAY_AGG(id ORDER BY notified_at DESC, id DESC), COUNT(*), COUNT(*) FILTER (WHERE is_new)
            FROM mine
            WHERE fold IS NOT NULL
            GROUP BY heading, fold
        ) every
        ORDER BY heading, stands_at DESC, notified_at DESC, newest DESC
        LIMIT :limit
        OFFSET :offset
    ) place
), page AS MATERIALIZED (
    SELECT notification.*, places.position, places.fold, places.size AS fold_size, places.new AS fold_new,
        CASE WHEN notification.id = places.newest THEN places.ids END AS fold_ids
    FROM places
        CROSS JOIN LATERAL UNNEST(COALESCE(places.ids[1:{$foldRows}], ARRAY[places.newest])) AS picked(id)
        INNER JOIN notification ON notification.id = picked.id
)
SQL;
    }

    /**
     * Who applauded the finishes of a fold, or was faster on its puzzles: everybody once however many of them they applauded, the newest first,
     * two of them with their name. Whoever the reader blocks is left out; whoever is private to the reader, or blocks
     * them, is counted and never named.
     *
     * @param array<string, list<string>> $folds a fold's key => all its notifications (NotificationFold::$ids)
     * @return array<string, NotificationFoldPeople>
     */
    public function peopleOfFolds(string $playerId, array $folds): array
    {
        if ($folds === []) {
            return [];
        }

        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('person');
        $notBlocked = HiddenPlayers::sqlExcludeBlockedBy('person.id', ':playerId');
        $query = <<<SQL
WITH fold_row AS (
    SELECT folded.fold, notification.id, notification.type, notification.actor_player_id, notification.target_solving_time_id
    FROM UNNEST(string_to_array(:folds, ','), string_to_array(:ids, ',')::uuid[]) AS folded(fold, id)
        INNER JOIN notification ON notification.id = folded.id AND notification.player_id = :playerId
), did AS (
    SELECT fold_row.fold, reaction.id, reaction.player_id, reaction.created_at AS at, NULL::uuid AS puzzle_id
    FROM fold_row
        INNER JOIN result_reaction reaction ON reaction.solving_time_id = fold_row.target_solving_time_id AND reaction.kind = 'applause'
    WHERE fold_row.type = 'ResultReactions'
    UNION ALL
    SELECT fold_row.fold, fold_row.id, COALESCE(fold_row.actor_player_id, result.player_id), result.tracked_at, result.puzzle_id
    FROM fold_row
        INNER JOIN puzzle_solving_time result ON result.id = fold_row.target_solving_time_id
    WHERE fold_row.type = 'FasterThanYou'
), person_of_fold AS (
    SELECT did.fold, person.id, person.name, person.code, person.avatar, person.country, MAX(did.at) AS at,
        -- Two at the same moment: in the order of the single rows
        (ARRAY_AGG(did.id ORDER BY did.at DESC, did.id DESC))[1] AS newest,
        ({$isPrivate} OR EXISTS (SELECT 1 FROM user_block ub WHERE ub.blocker_id = person.id AND ub.blocked_id = :playerId)) AS unnamed
    FROM did
        INNER JOIN player person ON person.id = did.player_id
    WHERE true{$notBlocked}
    GROUP BY did.fold, person.id
), numbered AS (
    SELECT person_of_fold.*, COUNT(*) OVER (PARTITION BY fold) AS people, ROW_NUMBER() OVER (PARTITION BY fold ORDER BY unnamed, at DESC, newest DESC) AS number
    FROM person_of_fold
)
SELECT fold, people, unnamed, id AS player_id, name AS player_name, code AS player_code, avatar AS player_avatar, country AS player_country,
    -- Two may have been faster on the same one
    (SELECT COUNT(DISTINCT did.puzzle_id) FROM did WHERE did.fold = numbered.fold) AS puzzles
FROM numbered
WHERE number <= 2
ORDER BY fold, number
SQL;

        $keys = [];
        $ids = [];

        foreach ($folds as $fold => $ofFold) {
            foreach ($ofFold as $id) {
                $keys[] = $fold;
                $ids[] = $id;
            }
        }

        /** @var list<array{fold: string, people: int, unnamed: bool, player_id: string, player_name: null|string, player_code: string, player_avatar: null|string, player_country: null|string, puzzles: int}> $rows */
        $rows = $this->database
            ->executeQuery($query, ['playerId' => $playerId, 'folds' => implode(',', $keys), 'ids' => implode(',', $ids)])
            ->fetchAllAssociative();
        $people = [];

        foreach ($rows as $row) {
            $people[$row['fold']] = ($people[$row['fold']] ?? new NotificationFoldPeople($row['people'], $row['puzzles']))->with($row);
        }

        return $people;
    }

    /**
     * The table's own clock: timestamps without a zone, in UTC
     */
    private static function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * Which ResultReactions and FasterThanYou rows exist for the reader right now - the page, the badge and the
     * dropdown pick with the same rule, so the bell never counts a row the list leaves out and "Show more" never loses
     * a page to a row dropped after the LIMIT (docs/features/home-feed/phase-3-reactions-share.md "The bell rows"):
     * - ResultReactions: some reaction is still there (👏, or a ♡ on the result's current puzzle) - left out once
     *   every reaction was withdrawn; the row itself stays, a later reaction reuses it (one row per result, ever);
     * - FasterThanYou: still true - the finisher public by their OWN setting and not opted out of rankings (the feed
     *   card's rule, GetBeatYourTime), the time not needing verification and still faster than the reader's best among
     *   the times logged before the finish.
     * - The rows about an event do not ask here whether it is public, they are written only then: official results after
     *   IsCompetitionPubliclyVisible::check(), and unpublishing refuses an event with results; partner requests only to
     *   events PartnerFinderEligibility qualifies, never a draft; participant linking (participant-linking.md §9.2) takes
     *   requests only on a public event, and "you are on the list", "no longer in your pair" (TeammateLeftNotifications) and
     *   "you have a spot" (SpotGivenNotifications) are written only while Competition::isPubliclyVisible().
     *   DraftVisibilityCoverageTest does not ask about this file any more: a new kind about an event decides here.
     *   Only TeammateLeft, SpotGiven, NamedAsTeammate, WholeTeamCancelled, WholeTeamHandedOver and the reminders ask at every reading too: the page they open is not found while it is hidden.
     * - The quiet notices: quietRowsShown().
     * - StopwatchTogether: as long as the page it opens is there for the reader (StopwatchJoinRules), a block either way included.
     * Other types skip the subqueries - NamedAsTeammate leaves with a block between the two, and as TeammateLeft, SpotGiven, the reminders and EventChanged while its event is not public.
     *
     * The reader's own flags are read by `reader.id = :playerId` - every caller binds it and picks only that reader's
     * rows - never correlated to `notification.player_id`: Postgres hashes a correlated EXISTS, a seq scan of the whole
     * `player` table (843 buffers, 5-8 ms on production, 2026-12-10) on every page for a reader with one social row;
     * bound, it is one primary-key lookup (an InitPlan).
     */
    private function socialRowsShown(): string
    {
        $finisherPublic = PrivateProfileAccess::sqlPublicByOwnSetting('finisher');
        $applauderNotBlocked = HiddenPlayers::sqlExcludeBlockedBy('rr.player_id', ':playerId');
        $eventIsPublic = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $commentsForReader = self::commentsForReader('sc', 'spst');
        $invitationIsThere = StopwatchJoinRules::sqlIsThereFor('invited', 'invited_to', ":now::timestamp - INTERVAL '" . StopwatchKind::HOURS_TO_JOIN . " hours'", $this->stopwatchSameClock->sqlIsOnFor('invited_to'));
        $invitationNoBlock = StopwatchJoinRules::sqlNoBlock('invited_to', ':playerId');
        // A reply row stays only while its reader may still open the result (a tracker gone private, an allow list
        // changed, a block since) - the row quotes the reply and names the puzzle
        $resultOpenToReader = PrivateProfileAccess::sqlResultOpenTo('spst', 'notification.player_id');
        $qaFlagOn = $this->puzzleQaFeature->isOn() ? 'TRUE' : 'FALSE';
        $qaPuzzleOpen = PuzzleQaRules::sqlPuzzleOpen('qa_puzzle');
        $qaQuestionShown = PuzzleQaRules::sqlShown('qa_sq', 'notification.player_id', '');
        $qaQuestionNoBlock = PuzzleQaRules::sqlNoBlockEitherWay('qa_sq.player_id', 'notification.player_id');
        $qaAnswersForReader = self::qaAnswersForReader('qa_sa', 'qa_sq');
        $qaAnswerShown = PuzzleQaRules::sqlShown('qa_st', 'notification.player_id', '') . ' AND ' . PuzzleQaRules::sqlNoBlockEitherWay('qa_sq.player_id', 'notification.player_id');

        return <<<SQL
 AND (notification.type NOT IN ('ResultReactions', 'FasterThanYou') OR (
        -- "Hide applause" (phase-4-comments.md): the reader's rows of it leave list and badge at once
        (notification.type <> 'ResultReactions' OR EXISTS (
            SELECT 1 FROM player reader WHERE reader.id = :playerId AND reader.reactions_opted_out = false
        ))
        AND (notification.type <> 'ResultReactions' OR EXISTS (
            SELECT 1
            FROM puzzle_solving_time rpst
                INNER JOIN result_reaction rr ON rr.solving_time_id = rpst.id
            WHERE rpst.id = notification.target_solving_time_id
                AND rr.kind = 'applause'{$applauderNotBlocked}
        ))
        AND (notification.type <> 'FasterThanYou' OR EXISTS (
            SELECT 1
            FROM puzzle_solving_time fpst
                INNER JOIN player finisher ON finisher.id = COALESCE(notification.actor_player_id, fpst.player_id)
            WHERE fpst.id = notification.target_solving_time_id
                AND {$finisherPublic}
                AND finisher.ranking_opted_out = false
                AND fpst.suspicious = false
                AND fpst.seconds_to_solve IS NOT NULL
                AND fpst.seconds_to_solve < (
                    SELECT MIN(before.seconds_to_solve)
                    FROM puzzle_solving_time before
                    WHERE before.player_id = notification.player_id
                        AND before.puzzle_id = fpst.puzzle_id
                        AND before.puzzling_type = 'solo'
                        AND before.seconds_to_solve IS NOT NULL
                        AND before.suspicious = false
                        AND before.pieces_placed IS NULL
                        AND before.tracked_at < fpst.tracked_at
                )
        ))
    ))
    -- Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Notifications"): FEED_QA on for the reader (or an admin),
    -- the puzzle open, the question live with no block either way between reader and asker; an answered row while an
    -- answer is still shown to the asker; a helpful row while the answer is live and the asker no block away
    AND (notification.type NOT IN ('PuzzleQuestionAsked', 'PuzzleQuestionAnswered', 'PuzzleAnswerHelpful') OR (
        EXISTS (SELECT 1 FROM player reader WHERE reader.id = :playerId AND ({$qaFlagOn} OR reader.is_admin))
        AND EXISTS (
            SELECT 1
            FROM puzzle_qa_entry qa_st
                INNER JOIN puzzle_qa_entry qa_sq ON qa_sq.id = COALESCE(qa_st.question_id, qa_st.id)
                INNER JOIN puzzle qa_puzzle ON qa_puzzle.id = qa_sq.puzzle_id
            WHERE qa_st.id = notification.target_puzzle_qa_entry_id
                AND {$qaPuzzleOpen}
                AND {$qaQuestionShown}
                AND {$qaQuestionNoBlock}
                AND (notification.type <> 'PuzzleAnswerHelpful' OR ({$qaAnswerShown}))
                AND (notification.type <> 'PuzzleQuestionAnswered' OR EXISTS (
                    SELECT 1 FROM puzzle_qa_entry qa_sa WHERE {$qaAnswersForReader}
                ))
        )
    ))
    AND (notification.type NOT IN ('ResultComments', 'ResultCommentReplies') OR (
        EXISTS (
            SELECT 1 FROM player reader
            WHERE reader.id = :playerId
                AND reader.comments_opted_out = false
        )
        AND EXISTS (
            SELECT 1
            FROM puzzle_solving_time spst
                INNER JOIN result_comment sc ON sc.solving_time_id = spst.id
            WHERE spst.id = notification.target_solving_time_id
                AND spst.suspicious = false
                AND spst.pieces_placed IS NULL
                AND {$resultOpenToReader}
                AND {$commentsForReader}
        )
    ))
    -- "Kim named you as a teammate": never across a block, whoever made it and whenever (registration.md "Named as a teammate")
    AND (notification.type <> 'NamedAsTeammate' OR NOT EXISTS (
        SELECT 1 FROM user_block between_them
        WHERE (between_them.blocker_id = :playerId AND between_them.blocked_id = notification.actor_player_id)
            OR (between_them.blocker_id = notification.actor_player_id AND between_them.blocked_id = :playerId)
    ))
    -- ... and like "Kim is no longer in your pair" and "You have a spot" only while the event is public: the page it opens is not found meanwhile
    AND (notification.type NOT IN ('NamedAsTeammate', 'TeammateLeft', 'WholeTeamCancelled', 'WholeTeamHandedOver', 'SpotGiven', 'RoundStartsSoon', 'EventTomorrow', 'EventChanged') OR EXISTS (
        SELECT 1
        FROM competition_participant about_them
        INNER JOIN competition c ON c.id = about_them.competition_id
        LEFT JOIN competition_series cs ON cs.id = c.series_id
        WHERE about_them.id = notification.target_competition_participant_id AND {$eventIsPublic}
    ))
    AND (notification.type <> 'StopwatchTogether' OR EXISTS (
        SELECT 1
        FROM stopwatch invited_to
        INNER JOIN stopwatch_person invited ON invited.stopwatch_id = invited_to.id AND invited.player_id = :playerId AND invited.gone_at IS NULL
        WHERE invited_to.id = notification.target_stopwatch_id AND {$invitationIsThere} AND {$invitationNoBlock}
    ))
SQL;
    }

    /**
     * The same for the quiet notices (docs/features/quiet-notices.md), apart from the rest: the count asks it only once there is one (countWithQuiet())
     * - WishlistOffers: one of its offers is still there for the reader (WishlistOfferRules).
     * - MonthReady: the card of its month was neither hidden nor shared (month-recap.md "The card").
     * - YearAgo: the result is still a nice memory of the reader's (YearAgoRules).
     */
    private function quietRowsShown(): string
    {
        $anyWishlistOffer = $this->getToldWishlistOffers->sqlAnyIsThere();
        $yearAgoIsThere = $this->getYearAgoResults->sqlIsThere();
        $monthTold = MonthRecapCalendar::sqlMonthToldAt('notification.notified_at');

        return <<<SQL

    AND (notification.type <> 'WishlistOffers' OR {$anyWishlistOffer})
    AND (notification.type <> 'YearAgo' OR {$yearAgoIsThere})
    AND (notification.type <> 'MonthReady' OR NOT EXISTS (
        SELECT 1 FROM month_recap_card month_card
        WHERE month_card.player_id = :playerId AND month_card.month = {$monthTold} AND (month_card.hidden_at IS NOT NULL OR month_card.shared_at IS NOT NULL)
    ))
SQL;
    }

    /**
     * The comments a ResultComments / ResultCommentReplies row is about, for its reader (docs/features/home-feed/
     * phase-4-comments.md): on the row's result, by somebody else, shown to the reader by the thread's rules (not
     * deleted, no block either way, not shadowed by an owner's block); for a reply row only replies in a sub-thread the
     * reader is part of (their live top-level comment, or a live reply of theirs under the same comment).
     */
    private static function commentsForReader(string $comment, string $pst): string
    {
        $shown = ResultCommentRules::sqlShown($comment, $pst, 'notification.player_id', '');
        $noBlock = ResultCommentRules::sqlNoBlockEitherWay($comment, 'notification.player_id');

        return <<<SQL
{$comment}.solving_time_id = {$pst}.id
    AND {$comment}.player_id <> notification.player_id
    AND {$shown}
    AND {$noBlock}
    AND (notification.type = 'ResultComments' OR {$comment}.parent_id IN (
        SELECT mine.id FROM result_comment mine
        WHERE mine.solving_time_id = {$pst}.id AND mine.player_id = notification.player_id AND mine.parent_id IS NULL AND mine.deleted_at IS NULL
        UNION ALL
        SELECT mine.parent_id FROM result_comment mine
        WHERE mine.solving_time_id = {$pst}.id AND mine.player_id = notification.player_id AND mine.parent_id IS NOT NULL AND mine.deleted_at IS NULL
    ))
SQL;
    }

    /**
     * The answers a PuzzleQuestionAnswered row is about, for its reader - the asker: under the question, by somebody
     * else, live, not by somebody the reader blocks or is blocked by (the shadow rule needs no more: the asker IS the
     * reader)
     */
    private static function qaAnswersForReader(string $answer, string $question): string
    {
        $noBlock = PuzzleQaRules::sqlNoBlockEitherWay("{$answer}.player_id", 'notification.player_id');

        return <<<SQL
{$answer}.question_id = {$question}.id
    AND {$answer}.deleted_at IS NULL
    AND {$answer}.player_id IS NOT NULL
    AND {$answer}.player_id <> notification.player_id
    AND {$noBlock}
SQL;
    }

    /**
     * The branches' rule about hidden players for the notification table alone: the page of forPlayer() is picked
     * with it, and the badge must not count what the list leaves out.
     */
    private function notHidden(): string
    {
        if ($this->hiddenPlayers->ids() === []) {
            return '';
        }

        return self::notHiddenBy(
            $this->hiddenPlayers->sqlExclude(...),
            $this->hiddenPlayers->sqlExcludeTeam(...),
        );
    }

    /**
     * notHidden() by the blocks of the reader bound as `:playerId` (bellForReader())
     */
    private static function notHiddenForReader(): string
    {
        return self::notHiddenBy(
            static fn (string $column): string => HiddenPlayers::sqlExcludeBlockedBy($column, ':playerId'),
            static fn (string $teamColumn): string => HiddenPlayers::sqlExcludeTeamBlockedBy($teamColumn, ':playerId'),
        );
    }

    /**
     * @param \Closure(string): string $exclude
     * @param \Closure(string): string $excludeTeam
     */
    private static function notHiddenBy(\Closure $exclude, \Closure $excludeTeam): string
    {
        $solvingTimeNotHidden = $exclude('COALESCE(notification.actor_player_id, pst.player_id)')
            . $excludeTeam('pst.team');
        $initiatorNotHidden = $exclude('conv.initiator_id');
        $partnerRequestNotHidden = $exclude('notification.actor_player_id');

        return <<<SQL
 AND (notification.target_solving_time_id IS NULL OR EXISTS (
        SELECT 1 FROM puzzle_solving_time pst WHERE pst.id = notification.target_solving_time_id{$solvingTimeNotHidden}
    ))
    AND (notification.target_conversation_id IS NULL OR EXISTS (
        SELECT 1 FROM conversation conv WHERE conv.id = notification.target_conversation_id{$initiatorNotHidden}
    ))
    AND (notification.target_partner_request_id IS NULL OR (TRUE{$partnerRequestNotHidden}))
    AND (notification.target_partner_listing_id IS NULL OR (TRUE{$partnerRequestNotHidden}))
    AND (notification.target_borrow_request_id IS NULL OR (TRUE{$partnerRequestNotHidden}))
    AND (notification.target_listing_request_id IS NULL OR (TRUE{$partnerRequestNotHidden}))
    AND (notification.target_puzzling_team_id IS NULL OR (TRUE{$partnerRequestNotHidden}))
    AND (notification.target_guest_link_request_id IS NULL OR (TRUE{$partnerRequestNotHidden}))
    AND (notification.target_data_import_batch_id IS NULL OR (TRUE{$partnerRequestNotHidden}))
    AND (notification.type <> 'CompetitionJoinInvited' OR (TRUE{$partnerRequestNotHidden}))
SQL;
    }
}
