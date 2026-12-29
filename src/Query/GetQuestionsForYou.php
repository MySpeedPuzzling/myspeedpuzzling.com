<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\HomeFeed\FeedMember;
use SpeedPuzzling\Web\Results\HomeFeed\QuestionForYou;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaRules;

/**
 * The questions routed to a player that still need help (docs/features/home-feed/phase-5-puzzle-qa.md "The feed card"):
 * the player's asks of the last CARD_DAYS, not dismissed ("Not now"), the question live and on an open puzzle, no block
 * either way with the asker, the asker not muted in the feed, not answered by the player, and still needing help - the
 * asker marked no answer "This helped" and fewer than RETIRED_AT answers are shown to the player (D-card-retire).
 *
 * Home also gets the ones the player answered in the last DONE_HOURS, as the card's done state ("You answered Kate ✓" -
 * D-card-in-place): an answer posted on the question page and Back to a Home loaded fresh (the apps drop their kept
 * pages on any form submit) showed no card at all, as if the question had vanished (device walk 2026-12-12). A done line
 * never takes an open card's place: at most CARDS of each.
 */
readonly final class GetQuestionsForYou
{
    public const int CARD_DAYS = 14;
    public const int CARDS = 2;
    public const int RETIRED_AT = 3;
    // How long Home keeps the done line of a question the viewer answered: the rest of the visit and the evening, never
    // a second day's feed
    public const int DONE_HOURS = 12;
    // "Asked to you" on "Your questions and tips" (puzzle_qa_mine): RECENT_DAYS back, paged (recentFor())
    public const int RECENT_DAYS = 30;
    public const int RECENT_PAGE = 20;

    // The asker muted in the feed: from the caller's :muted list, or read from the viewer's own feed_settings row
    private const string MUTED_PARAMETER = 'NOT (:muted::jsonb @> jsonb_build_array(CAST(q.player_id AS TEXT)))';
    private const string MUTED_SETTINGS = 'NOT EXISTS (SELECT 1 FROM feed_settings fs WHERE fs.player_id = CAST(:viewer AS UUID) AND fs.hidden_player_ids @> jsonb_build_array(LOWER(CAST(q.player_id AS TEXT))))';

    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Home's cards: at most CARDS still needing the viewer and at most CARDS answered by the viewer in the last
     * DONE_HOURS (their done state), newest first
     *
     * @param list<string> $hiddenPlayerIds the viewer's feed mutes
     * @return list<QuestionForYou>
     */
    public function forViewer(string $viewerId, array $hiddenPlayerIds): array
    {
        $rows = $this->database->executeQuery($this->sql('', self::MUTED_PARAMETER, '', withDone: true, perKind: self::CARDS), [
            ...$this->parameters($viewerId, self::CARD_DAYS),
            'muted' => json_encode(array_map('strtolower', $hiddenPlayerIds), JSON_THROW_ON_ERROR),
            'done_since' => $this->clock->now()->modify('-' . self::DONE_HOURS . ' hours')->format('Y-m-d H:i:s'),
        ])->fetchAllAssociative();

        return array_map(self::fromRow(...), $rows);
    }

    /**
     * "Asked to you" on "Your questions and tips" (docs/features/home-feed/phase-5-puzzle-qa.md "Your questions and
     * tips"): the asks of the last RECENT_DAYS (not CARD_DAYS), newest first, RECENT_PAGE a page plus one to tell whether
     * there is more, so a routed solver finds an older ask again. The card's safety rules all hold (the question live, the
     * puzzle open, no block either way, the feed mutes, the asker masked) and so does "not answered by the player" (their
     * answers are on the same page); its "still needs help" rules do not - an ask put off with "Not now" means later, not
     * never, and a question settled by others (the asker's "This helped", RETIRED_AT answers) stays readable, its
     * "This helped" told by `helpedAsker`. ONE statement: the feed mutes are read inside it (feed_settings).
     *
     * @return list<QuestionForYou>
     */
    public function recentFor(string $viewerId, int $offset): array
    {
        $limit = 'LIMIT ' . (self::RECENT_PAGE + 1) . ' OFFSET ' . max(0, $offset);
        $rows = $this->database->executeQuery($this->sql('', self::MUTED_SETTINGS, $limit, stillNeedsHelp: false), [
            ...$this->parameters($viewerId, self::RECENT_DAYS),
        ])->fetchAllAssociative();

        return array_map(self::fromRow(...), $rows);
    }

    /**
     * Which of these question cards still need the viewer (the apps' card refresh - the rest turn into their done state)
     *
     * @param list<string> $questionIds
     * @return list<string>
     */
    public function stillOpen(string $viewerId, array $questionIds): array
    {
        $ids = array_values(array_filter(array_map('strtolower', $questionIds), static fn (string $id): bool => Uuid::isValid($id)));

        if ($ids === []) {
            return [];
        }

        $list = implode(', ', array_map(static fn (string $id): string => "'{$id}'::uuid", array_slice($ids, 0, self::CARDS)));
        $rows = $this->database->executeQuery($this->sql(" AND q.id IN ({$list})", self::MUTED_PARAMETER, ''), [
            ...$this->parameters($viewerId, self::CARD_DAYS),
            'muted' => '[]',
        ])->fetchAllAssociative();

        return array_map(static fn (array $row): string => is_string($row['question_id']) ? $row['question_id'] : '', $rows);
    }

    /**
     * @param bool $stillNeedsHelp the card's rules (Home, the apps' refresh): not put off with "Not now", not settled by
     *                             the asker's "This helped" nor by RETIRED_AT answers. "Asked to you" lists those too.
     * @param bool $withDone also the questions the viewer answered in the last DONE_HOURS (Home's done lines), whatever
     *                       happened to them since (the viewer's answer may be the third, or the one that helped)
     * @param null|int $perKind at most this many open and this many answered ones (Home)
     */
    private function sql(string $extra, string $notMuted, string $limit, bool $stillNeedsHelp = true, bool $withDone = false, null|int $perKind = null): string
    {
        $open = PuzzleQaRules::sqlPuzzleOpen('puzzle');
        $askerPrivate = $this->privateProfileAccess->sqlIsPrivate('asker');
        $answerShown = PuzzleQaRules::sqlShown('ans', 'CAST(:viewer AS UUID)', ' AND NOT EXISTS (SELECT 1 FROM user_block own_block WHERE own_block.blocker_id = CAST(:viewer AS UUID) AND own_block.blocked_id = ans.player_id)');
        $retiredAt = self::RETIRED_AT;
        $dismissed = $stillNeedsHelp ? 'AND a.dismissed_at IS NULL' : '';
        $needsHelp = $stillNeedsHelp ? <<<SQL
    AND NOT EXISTS (
        SELECT 1 FROM puzzle_qa_entry ans
            INNER JOIN puzzle_qa_helpful h ON h.entry_id = ans.id AND h.player_id = q.player_id
        WHERE ans.question_id = q.id AND ans.deleted_at IS NULL
    )
    AND (SELECT COUNT(ans.id) FROM puzzle_qa_entry ans WHERE ans.question_id = q.id AND {$answerShown}) < {$retiredAt}
SQL : '';
        // The asker marked an answer the viewer is shown "This helped" - only "Asked to you" can list such a question
        $helpedAsker = $stillNeedsHelp ? 'false' : <<<SQL
EXISTS (
        SELECT 1 FROM puzzle_qa_entry ans
            INNER JOIN puzzle_qa_helpful h ON h.entry_id = ans.id AND h.player_id = q.player_id
        WHERE ans.question_id = q.id AND {$answerShown}
    )
SQL;
        $answeredByViewer = <<<SQL
EXISTS (
        SELECT 1 FROM puzzle_qa_entry mine
        WHERE mine.question_id = q.id AND mine.player_id = CAST(:viewer AS UUID) AND mine.deleted_at IS NULL
    )
SQL;
        $done = $withDone ? <<<SQL
    OR EXISTS (
        SELECT 1 FROM puzzle_qa_entry mine
        WHERE mine.question_id = q.id AND mine.player_id = CAST(:viewer AS UUID) AND mine.deleted_at IS NULL
            AND mine.created_at >= :done_since
    )
SQL : '';
        $perKindFilter = $perKind !== null ? "WHERE nth <= {$perKind}" : '';

        return <<<SQL
SELECT * FROM (
SELECT
    q.id::text AS question_id,
    q.content,
    q.language,
    a.asked_at,
    puzzle.id::text AS puzzle_id,
    puzzle.name AS puzzle_name,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
    puzzle.pieces_count,
    brand.name AS brand_name,
    {$askerPrivate} AS asker_is_private,
    CASE WHEN {$askerPrivate} THEN NULL ELSE asker.id::text END AS asker_id,
    CASE WHEN {$askerPrivate} THEN NULL ELSE asker.name END AS asker_name,
    CASE WHEN {$askerPrivate} THEN NULL ELSE asker.code END AS asker_code,
    CASE WHEN {$askerPrivate} THEN NULL ELSE asker.avatar END AS asker_avatar,
    CASE WHEN {$askerPrivate} THEN NULL ELSE asker.country END AS asker_country,
    (SELECT COUNT(ans.id) FROM puzzle_qa_entry ans WHERE ans.question_id = q.id AND {$answerShown}) AS answer_count,
    {$helpedAsker} AS helped_asker,
    (
        SELECT MIN(mine.seconds_to_solve)
        FROM puzzle_solving_time mine
        WHERE mine.player_id = CAST(:viewer AS UUID)
            AND mine.puzzle_id = q.puzzle_id
            AND mine.puzzling_type = 'solo'
            AND mine.seconds_to_solve IS NOT NULL
            AND mine.suspicious = false
            AND mine.pieces_placed IS NULL
    ) AS viewer_seconds,
    {$answeredByViewer} AS answered_by_viewer,
    a.asked_at AS sort_at,
    q.id AS sort_id,
    ROW_NUMBER() OVER (PARTITION BY {$answeredByViewer} ORDER BY a.asked_at DESC, q.id DESC) AS nth
FROM puzzle_question_ask a
    INNER JOIN puzzle_qa_entry q ON q.id = a.question_id
    INNER JOIN puzzle ON puzzle.id = q.puzzle_id
    LEFT JOIN manufacturer brand ON brand.id = puzzle.manufacturer_id
    INNER JOIN player asker ON asker.id = q.player_id
WHERE a.player_id = CAST(:viewer AS UUID)
    AND a.asked_at >= :since
    AND q.deleted_at IS NULL
    AND {$open}
    AND {$notMuted}
    AND NOT EXISTS (
        SELECT 1 FROM user_block ub
        WHERE (ub.blocker_id = CAST(:viewer AS UUID) AND ub.blocked_id = q.player_id)
            OR (ub.blocker_id = q.player_id AND ub.blocked_id = CAST(:viewer AS UUID))
    )
    {$dismissed}
    AND (
        (NOT {$answeredByViewer}
{$needsHelp})
{$done}
    )
    {$extra}
) cards
{$perKindFilter}
ORDER BY sort_at DESC, sort_id DESC
{$limit}
SQL;
    }

    /**
     * @return array<string, string>
     */
    private function parameters(string $viewerId, int $days): array
    {
        $now = $this->clock->now();

        return [
            'viewer' => $viewerId,
            'now' => $now->format('Y-m-d H:i:s'),
            'since' => $now->modify('-' . $days . ' days')->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function fromRow(array $row): QuestionForYou
    {
        $private = (bool) $row['asker_is_private'];
        $string = static fn (mixed $value): null|string => is_string($value) ? $value : null;
        assert(is_string($row['question_id']) && is_string($row['puzzle_id']) && is_string($row['puzzle_name']) && is_string($row['content']) && is_string($row['language']) && is_string($row['asked_at']));

        return new QuestionForYou(
            questionId: $row['question_id'],
            asker: $private
                ? FeedMember::masked()
                : new FeedMember($string($row['asker_id']), $string($row['asker_name']), $string($row['asker_code']), $string($row['asker_avatar']), $string($row['asker_country']), false),
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            puzzleImage: $string($row['puzzle_image']),
            piecesCount: is_numeric($row['pieces_count']) ? (int) $row['pieces_count'] : 0,
            brandName: $string($row['brand_name']),
            content: $row['content'],
            language: $row['language'],
            answerCount: is_numeric($row['answer_count']) ? (int) $row['answer_count'] : 0,
            viewerSeconds: is_numeric($row['viewer_seconds']) ? (int) $row['viewer_seconds'] : null,
            askedAt: new DateTimeImmutable($row['asked_at']),
            helpedAsker: (bool) $row['helped_asker'],
            answeredByViewer: (bool) $row['answered_by_viewer'],
        );
    }
}
