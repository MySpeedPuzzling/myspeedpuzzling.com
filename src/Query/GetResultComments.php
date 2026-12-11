<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ResultComment;
use SpeedPuzzling\Web\Results\ResultSocial\CommentSummary;
use SpeedPuzzling\Web\Results\ResultSocial\CommentThread;
use SpeedPuzzling\Web\Results\ResultSocial\MyResultComment;
use SpeedPuzzling\Web\Results\ResultSocial\ResultCommentView;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\ResultSocial\ResultCommentRules;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

/**
 * Comments on results (docs/features/home-feed/phase-4-comments.md "Read model"). Every statement keeps the thread's
 * rules 2-4 (ResultCommentRules): deleted comments gone, authors the viewer blocks left out (HiddenPlayers, filtered
 * inside the counted set), comments of authors an owner blocks shown to their author only; a private author not
 * revealed to the viewer is masked - no id, name, code, avatar or country leaves the statement. Callers pass only
 * results the viewer may open (GetReactableResult); rule 1 (displayable) is checked here for the counts.
 */
readonly final class GetResultComments
{
    // Top-level comments in one window of the thread ("Show earlier comments" loads the next)
    public const int WINDOW = 20;
    // A thread is read whole up to this many comments (a fraction of results get comments at all)
    public const int MAX_ROWS = 1000;
    public const int MINE_PAGE = 30;
    public const int MAX_IDS = 60;

    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The thread's window for the viewer: the newest WINDOW top-level comments (oldest first), or the WINDOW before
     * `$beforeId`, or - for a deep link - the window reaching back to `$focusId`'s top-level comment. Each with every
     * reply the viewer may see. A deleted or hidden top-level comment stays as a tombstone only while it has replies
     * the viewer sees. One statement.
     */
    public function thread(string $timeId, null|string $viewerId, null|string $beforeId = null, null|string $focusId = null): CommentThread
    {
        if (Uuid::isValid($timeId) === false) {
            return new CommentThread($timeId, [], 0, 0);
        }

        $viewer = self::uuidOrNull($viewerId);
        $shown = ResultCommentRules::sqlShown('c', 'pst', 'CAST(:viewer AS UUID)', $this->hiddenPlayers->sqlExclude('c.player_id'));
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('a');
        $max = self::MAX_ROWS;

        $sql = <<<SQL
WITH rows AS MATERIALIZED (
    SELECT c.id, c.parent_id, c.reply_to_id, c.player_id, c.content, c.created_at, c.edited_at, c.deleted_at,
        {$shown} AS shown
    FROM result_comment c
        INNER JOIN puzzle_solving_time pst ON pst.id = c.solving_time_id
    WHERE c.solving_time_id = :timeId
    ORDER BY c.created_at, c.id
    LIMIT {$max}
)
SELECT
    rows.id,
    rows.parent_id,
    rows.reply_to_id,
    rows.shown,
    (rows.deleted_at IS NOT NULL) AS deleted,
    rows.created_at,
    rows.edited_at,
    (rows.player_id = CAST(:viewer AS UUID) IS TRUE) AS is_own,
    CASE WHEN rows.shown THEN rows.content END AS content,
    -- Masked: a private author not revealed to the viewer - the viewer's own comments never
    (rows.shown AND {$isPrivate} AND (rows.player_id = CAST(:viewer AS UUID)) IS NOT TRUE) AS masked,
    CASE WHEN rows.shown AND ({$isPrivate} AND (rows.player_id = CAST(:viewer AS UUID)) IS NOT TRUE) = false THEN a.id END AS author_id,
    CASE WHEN rows.shown AND ({$isPrivate} AND (rows.player_id = CAST(:viewer AS UUID)) IS NOT TRUE) = false THEN a.name END AS author_name,
    CASE WHEN rows.shown AND ({$isPrivate} AND (rows.player_id = CAST(:viewer AS UUID)) IS NOT TRUE) = false THEN a.code END AS author_code,
    CASE WHEN rows.shown AND ({$isPrivate} AND (rows.player_id = CAST(:viewer AS UUID)) IS NOT TRUE) = false THEN a.avatar END AS author_avatar,
    CASE WHEN rows.shown AND ({$isPrivate} AND (rows.player_id = CAST(:viewer AS UUID)) IS NOT TRUE) = false THEN a.country END AS author_country
FROM rows
    INNER JOIN player a ON a.id = rows.player_id
ORDER BY rows.created_at, rows.id
SQL;

        /** @var list<array{id: string, parent_id: null|string, reply_to_id: null|string, shown: bool, deleted: bool, created_at: string, edited_at: null|string, is_own: bool, content: null|string, masked: bool, author_id: null|string, author_name: null|string, author_code: null|string, author_avatar: null|string, author_country: null|string}> $rows */
        $rows = $this->database->executeQuery($sql, [
            'timeId' => $timeId,
            'viewer' => $viewer,
        ])->fetchAllAssociative();

        $utc = new DateTimeZone('UTC');
        $editableAfter = $this->clock->now()->modify('-' . ResultComment::EDIT_WINDOW_MINUTES . ' minutes');
        /** @var array<string, list<ResultCommentView>> $repliesOf */
        $repliesOf = [];
        /** @var list<array{row: array{id: string, parent_id: null|string, reply_to_id: null|string, shown: bool, deleted: bool, created_at: string, edited_at: null|string, is_own: bool, content: null|string, masked: bool, author_id: null|string, author_name: null|string, author_code: null|string, author_avatar: null|string, author_country: null|string}}> $topLevel */
        $topLevel = [];
        $ids = [];
        $count = 0;

        foreach ($rows as $row) {
            $ids[$row['id']] = true;
        }

        foreach ($rows as $row) {
            // A reply whose parent is gone (account deletion: SET NULL) is top level - so is one past MAX_ROWS' parent
            $parentId = $row['parent_id'] !== null && isset($ids[$row['parent_id']]) ? $row['parent_id'] : null;

            if ($parentId === null) {
                $topLevel[] = ['row' => $row];

                if ($row['shown']) {
                    $count++;
                }

                continue;
            }

            if ($row['shown']) {
                $repliesOf[$parentId][] = self::view($row, $utc, $editableAfter);
                $count++;
            }
        }

        // A reply to a reply names the reply it answers - only one the viewer is shown, read from its own view
        $replyToOf = array_column($rows, 'reply_to_id', 'id');

        foreach ($repliesOf as $parentId => $replies) {
            $byId = array_column($replies, null, 'id');

            foreach ($replies as $index => $reply) {
                $replyToId = $replyToOf[$reply->id] ?? null;

                if ($replyToId !== null && isset($byId[$replyToId])) {
                    $repliesOf[$parentId][$index] = $reply->withReplyTo($byId[$replyToId]);
                }
            }
        }

        /** @var list<ResultCommentView> $comments */
        $comments = [];

        foreach ($topLevel as ['row' => $row]) {
            $replies = $repliesOf[$row['id']] ?? [];

            if ($row['shown']) {
                $comments[] = self::view($row, $utc, $editableAfter)->withReplies($replies);

                continue;
            }

            if ($replies === []) {
                continue;
            }

            // A tombstone: no author, no text, no id of a player - only where its replies are
            $comments[] = new ResultCommentView(
                id: $row['id'],
                parentId: null,
                state: $row['deleted'] ? ResultCommentView::DELETED : ResultCommentView::HIDDEN,
                authorId: null,
                authorName: null,
                authorCode: null,
                authorAvatar: null,
                authorCountry: null,
                authorMasked: false,
                content: null,
                createdAt: new DateTimeImmutable($row['created_at'], $utc),
                editedAt: null,
                isOwn: false,
                replies: $replies,
            );
        }

        // The window: the newest WINDOW top-level comments, or the WINDOW before $beforeId; a deep link widens it back
        $end = count($comments);

        if ($beforeId !== null) {
            foreach ($comments as $index => $comment) {
                if ($comment->id === strtolower($beforeId)) {
                    $end = $index;

                    break;
                }
            }
        }

        $start = max(0, $end - self::WINDOW);

        if ($focusId !== null && $beforeId === null) {
            foreach ($comments as $index => $comment) {
                $inside = $comment->id === strtolower($focusId);

                foreach ($comment->replies as $reply) {
                    $inside = $inside || $reply->id === strtolower($focusId);
                }

                if ($inside) {
                    $start = min($start, $index);

                    break;
                }
            }
        }

        return new CommentThread(
            timeId: strtolower($timeId),
            comments: array_slice($comments, $start, $end - $start),
            earlier: $start,
            count: $count,
        );
    }

    /**
     * The count of what the viewer is shown per result (rules 1-4) - one grouped statement per page of finish cards or
     * per result detail; ids that do not exist are left out. In the same statement the unread mark ("N new",
     * docs/features/home-feed/phase-4-comments.md "Unread mark"): of the comments counted, those by others written after
     * the viewer's read mark (`result_comment_read`, joined by its unique key) - only for a participant of the thread (a
     * registered owner, or a player who wrote a comment on it, live or deleted). Without a mark an owner has read
     * nothing yet; a commenter has read up to their own newest comment (writing is reading - also for comments written
     * before the marks existed). A subset of the counted comments by construction, so it never tells of a comment the
     * viewer is not shown. A guest's statement is the count alone.
     *
     * @param list<string> $timeIds
     * @return array<string, CommentSummary> keyed by the time id (lower case)
     */
    public function summariesFor(array $timeIds, null|string $viewerId, bool $viewerIsAdmin): array
    {
        $ids = array_values(array_unique(array_map('strtolower', array_filter($timeIds, static fn (string $id): bool => Uuid::isValid($id)))));
        $ids = array_slice($ids, 0, self::MAX_IDS);

        if ($ids === []) {
            return [];
        }

        $viewer = self::uuidOrNull($viewerId);
        $viewerSql = 'CAST(:viewer AS UUID)';
        $shown = ResultCommentRules::sqlShown('c', 'pst', $viewerSql, $this->hiddenPlayers->sqlExclude('c.player_id'));
        $threadShown = $this->sqlThreadShown($viewerSql, $viewerIsAdmin);

        if ($viewer === null) {
            // A guest: no read mark, nobody's participant - the count alone
            $sql = <<<SQL
SELECT
    summary.time_id,
    summary.thread_shown,
    CASE WHEN summary.thread_shown THEN (
        SELECT COUNT(c.id)
        FROM result_comment c
            INNER JOIN puzzle_solving_time pst ON pst.id = c.solving_time_id
        WHERE c.solving_time_id = summary.time_id
            AND {$shown}
    ) ELSE 0 END AS shown_count,
    0 AS unread_count
FROM (
    SELECT
        pst.id AS time_id,
        -- Rule 1: displayable, or closed only because the time needs verification and the viewer is an owner / admin
        {$threadShown} AS thread_shown
    FROM puzzle_solving_time pst
        INNER JOIN puzzle p ON p.id = pst.puzzle_id
    WHERE pst.id IN (:ids)
) summary
SQL;
        } else {
            $isOwner = ResultCommentRules::sqlIsOwner('pst', $viewerSql);
            $sql = <<<SQL
SELECT
    summary.time_id,
    summary.thread_shown,
    COALESCE(counted.shown_count, 0) AS shown_count,
    COALESCE(counted.unread_count, 0) AS unread_count
FROM (
    SELECT
        pst.id AS time_id,
        -- Rule 1: displayable, or closed only because the time needs verification and the viewer is an owner / admin
        {$threadShown} AS thread_shown,
        -- A participant of the thread: a registered owner, or wrote a comment on it (live or deleted)
        ({$isOwner} OR own.last_at IS NOT NULL) AS participant,
        -- Read up to: the mark, or the viewer's own newest comment when later (writing is reading)
        GREATEST(mark.read_at, own.last_at) AS read_mark
    FROM puzzle_solving_time pst
        INNER JOIN puzzle p ON p.id = pst.puzzle_id
        LEFT JOIN result_comment_read mark ON mark.player_id = {$viewerSql} AND mark.solving_time_id = pst.id
        -- The viewer's own newest comment on the result: read from the result's few comments (FILTER, not WHERE - else
        -- Postgres turns MAX into a backward walk over all of the viewer's comments by result_comment_player_created)
        LEFT JOIN LATERAL (
            SELECT MAX(own_comment.created_at) FILTER (WHERE own_comment.player_id = {$viewerSql}) AS last_at
            FROM result_comment own_comment
            WHERE own_comment.solving_time_id = pst.id
        ) own ON TRUE
    WHERE pst.id IN (:ids)
) summary
    -- One pass over the result's comments: the shown ones counted, and those new to a participant among them
    LEFT JOIN LATERAL (
        SELECT
            COUNT(c.id) AS shown_count,
            COUNT(c.id) FILTER (
                WHERE summary.participant
                    AND c.player_id <> {$viewerSql}
                    AND (summary.read_mark IS NULL OR c.created_at > summary.read_mark)
            ) AS unread_count
        FROM result_comment c
            INNER JOIN puzzle_solving_time pst ON pst.id = c.solving_time_id
        WHERE c.solving_time_id = summary.time_id
            AND {$shown}
    ) counted ON summary.thread_shown
SQL;
        }

        /** @var list<array{time_id: string, thread_shown: bool, shown_count: int, unread_count: int}> $rows */
        $rows = $this->database->executeQuery($sql, [
            'ids' => $ids,
            'viewer' => $viewer,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ], [
            'ids' => ArrayParameterType::STRING,
        ])->fetchAllAssociative();

        $summaries = [];

        foreach ($rows as $row) {
            $summaries[strtolower($row['time_id'])] = new CommentSummary(
                timeId: $row['time_id'],
                count: (int) $row['shown_count'],
                threadShown: $row['thread_shown'],
                unread: (int) $row['unread_count'],
            );
        }

        return $summaries;
    }

    /**
     * The comments the viewer is shown on many results, as plain numbers - the profile's Solved puzzles list, which
     * shows counts only (docs/features/home-feed/phase-4-comments.md "On the profile"): ONE grouped statement however
     * many rows are shown (no id cap - "Show more" grows the list by 50), the same rules as summariesFor() (rule 1 per
     * result, rules 2-4 per comment), results without any left out.
     *
     * @param list<string> $timeIds
     * @return array<string, int> keyed by the time id (lower case); only counts above 0
     */
    public function shownTotals(array $timeIds, null|string $viewerId, bool $viewerIsAdmin): array
    {
        $ids = array_values(array_unique(array_map('strtolower', array_filter($timeIds, static fn (string $id): bool => Uuid::isValid($id)))));

        if ($ids === []) {
            return [];
        }

        $viewerSql = 'CAST(:viewer AS UUID)';
        $shown = ResultCommentRules::sqlShown('c', 'pst', $viewerSql, $this->hiddenPlayers->sqlExclude('c.player_id'));
        $threadShown = $this->sqlThreadShown($viewerSql, $viewerIsAdmin);

        $sql = <<<SQL
SELECT c.solving_time_id AS time_id, COUNT(c.id) AS shown_count
FROM result_comment c
    INNER JOIN puzzle_solving_time pst ON pst.id = c.solving_time_id
    INNER JOIN puzzle p ON p.id = pst.puzzle_id
WHERE c.solving_time_id IN (:ids)
    AND {$threadShown}
    AND {$shown}
GROUP BY c.solving_time_id
SQL;

        /** @var list<array{time_id: string, shown_count: int}> $rows */
        $rows = $this->database->executeQuery($sql, [
            'ids' => $ids,
            'viewer' => self::uuidOrNull($viewerId),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ], [
            'ids' => ArrayParameterType::STRING,
        ])->fetchAllAssociative();

        $totals = [];

        foreach ($rows as $row) {
            $totals[strtolower($row['time_id'])] = (int) $row['shown_count'];
        }

        return $totals;
    }

    /**
     * Rule 1 of a result (`pst`, its puzzle `p`): displayable, or closed only because the time needs verification and
     * the viewer is an owner / admin
     */
    private function sqlThreadShown(string $viewerSql, bool $viewerIsAdmin): string
    {
        $isOwner = ResultCommentRules::sqlIsOwner('pst', $viewerSql);
        $secret = PuzzleSecrecy::sqlSecret('p');
        $notRelay = IsRelayResult::notRelay('pst');
        $admin = $viewerIsAdmin ? 'TRUE' : 'FALSE';

        return "(pst.player_id IS NOT NULL AND pst.pieces_placed IS NULL AND {$notRelay} AND NOT {$secret}"
            . " AND (pst.suspicious = false OR {$admin} OR {$isOwner}))";
    }

    /**
     * "Your comments" (My data, D-own-earlier): the player's own comments, newest first, deleted ones within the 30
     * days they are kept. Never another player's id or text; the puzzle's name only while the player may still open
     * the result (else null - "A result you can no longer see").
     *
     * @return list<MyResultComment>
     */
    public function mine(string $playerId, int $offset = 0): array
    {
        if (Uuid::isValid($playerId) === false) {
            return [];
        }

        $trackerPrivate = $this->privateProfileAccess->sqlIsPrivate('tracker');
        $notHidden = $this->hiddenPlayers->sqlExclude('pst.player_id');
        $secret = PuzzleSecrecy::sqlSecret('p');
        $limit = self::MINE_PAGE + 1;

        $sql = <<<SQL
SELECT
    c.id,
    c.solving_time_id AS time_id,
    c.content,
    c.created_at,
    c.edited_at,
    c.deleted_at,
    (c.parent_id IS NOT NULL) AS is_reply,
    -- The day it was logged: a solve day known only to its month or year is never printed as a day here
    pst.tracked_at AS result_at,
    CASE WHEN NOT {$secret} AND (pst.player_id = :playerId OR (COALESCE({$trackerPrivate}, false) = false {$notHidden})) THEN p.name END AS puzzle_name
FROM result_comment c
    INNER JOIN puzzle_solving_time pst ON pst.id = c.solving_time_id
    INNER JOIN puzzle p ON p.id = pst.puzzle_id
    LEFT JOIN player tracker ON tracker.id = pst.player_id
WHERE c.player_id = :playerId
    AND c.content <> ''
ORDER BY c.created_at DESC, c.id DESC
LIMIT :limit OFFSET :offset
SQL;

        /** @var list<array{id: string, time_id: string, content: string, created_at: string, edited_at: null|string, deleted_at: null|string, is_reply: bool, result_at: string, puzzle_name: null|string}> $rows */
        $rows = $this->database->executeQuery($sql, [
            'playerId' => $playerId,
            'limit' => $limit,
            'offset' => max(0, $offset),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ])->fetchAllAssociative();

        $utc = new DateTimeZone('UTC');

        return array_map(static fn (array $row): MyResultComment => new MyResultComment(
            id: $row['id'],
            timeId: $row['time_id'],
            content: $row['content'],
            createdAt: new DateTimeImmutable($row['created_at'], $utc),
            editedAt: $row['edited_at'] !== null ? new DateTimeImmutable($row['edited_at'], $utc) : null,
            deletedAt: $row['deleted_at'] !== null ? new DateTimeImmutable($row['deleted_at'], $utc) : null,
            isReply: $row['is_reply'],
            resultAt: new DateTimeImmutable($row['result_at'], $utc),
            puzzleName: $row['puzzle_name'],
        ), $rows);
    }

    /**
     * One comment the viewer is shown (rules 2-4) - a reply's parent, the report form, "Block this puzzler": null when
     * it is unknown, deleted, by an author the viewer blocks, or shadowed for anybody but its author. Rule 1 (the
     * viewer may open the result) is the caller's (GetReactableResult on `timeId`).
     *
     * @return null|array{id: string, time_id: string, parent_id: null|string, author_id: string, content: string}
     */
    public function shownTo(string $commentId, null|string $viewerId): null|array
    {
        if (Uuid::isValid($commentId) === false) {
            return null;
        }

        $shown = ResultCommentRules::sqlShown('c', 'pst', 'CAST(:viewer AS UUID)', $this->hiddenPlayers->sqlExclude('c.player_id'));

        /** @var false|array{id: string, time_id: string, parent_id: null|string, author_id: string, content: string} $row */
        $row = $this->database->executeQuery(<<<SQL
SELECT c.id, c.solving_time_id AS time_id, c.parent_id, c.player_id AS author_id, c.content
FROM result_comment c
    INNER JOIN puzzle_solving_time pst ON pst.id = c.solving_time_id
WHERE c.id = :commentId
    AND {$shown}
SQL, [
            'commentId' => $commentId,
            'viewer' => self::uuidOrNull($viewerId),
        ])->fetchAssociative();

        return $row === false ? null : $row;
    }

    /**
     * The player wrote a comment on the result - live or deleted: a participant of its thread (the unread mark)
     */
    public function hasCommentedOn(string $timeId, string $playerId): bool
    {
        if (Uuid::isValid($timeId) === false || Uuid::isValid($playerId) === false) {
            return false;
        }

        return (bool) $this->database->executeQuery(
            'SELECT EXISTS (SELECT 1 FROM result_comment WHERE solving_time_id = :timeId AND player_id = :playerId)',
            ['timeId' => $timeId, 'playerId' => $playerId],
        )->fetchOne();
    }

    public function hasAnyOf(string $playerId): bool
    {
        if (Uuid::isValid($playerId) === false) {
            return false;
        }

        return (bool) $this->database->executeQuery(
            "SELECT EXISTS (SELECT 1 FROM result_comment WHERE player_id = :playerId AND content <> '')",
            ['playerId' => $playerId],
        )->fetchOne();
    }

    /**
     * @param array{id: string, parent_id: null|string, reply_to_id: null|string, shown: bool, deleted: bool, created_at: string, edited_at: null|string, is_own: bool, content: null|string, masked: bool, author_id: null|string, author_name: null|string, author_code: null|string, author_avatar: null|string, author_country: null|string} $row
     */
    private static function view(array $row, DateTimeZone $utc, DateTimeImmutable $editableAfter): ResultCommentView
    {
        $createdAt = new DateTimeImmutable($row['created_at'], $utc);

        return new ResultCommentView(
            id: $row['id'],
            parentId: $row['parent_id'],
            state: ResultCommentView::LIVE,
            authorId: $row['author_id'],
            authorName: $row['author_name'],
            authorCode: $row['author_code'],
            authorAvatar: $row['author_avatar'],
            authorCountry: $row['author_country'],
            authorMasked: $row['masked'],
            content: $row['content'],
            createdAt: $createdAt,
            editedAt: $row['edited_at'] !== null ? new DateTimeImmutable($row['edited_at'], $utc) : null,
            isOwn: $row['is_own'],
            editable: $row['is_own'] && $createdAt > $editableAfter,
        );
    }

    private static function uuidOrNull(null|string $id): null|string
    {
        return $id !== null && Uuid::isValid($id) ? strtolower($id) : null;
    }
}
