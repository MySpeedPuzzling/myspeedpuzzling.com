<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Nette\Utils\Json;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\PuzzleQa\PuzzleQaEntryView;
use SpeedPuzzling\Web\Results\PuzzleQa\PuzzleQaGuestEntry;
use SpeedPuzzling\Web\Results\PuzzleQa\PuzzleQaGuestQuestion;
use SpeedPuzzling\Web\Results\PuzzleQa\PuzzleQaOwnEntry;
use SpeedPuzzling\Web\Results\PuzzleQa\PuzzleQaQuestionPage;
use SpeedPuzzling\Web\Results\PuzzleQa\PuzzleQaSection;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaRules;
use SpeedPuzzling\Web\Value\PuzzleQaKind;

/**
 * The read side of puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Read model and endpoints"). Every statement
 * keeps the one predicate (PuzzleQaRules - the puzzle open, not deleted, the author not hidden for the viewer, the shadow
 * rule), masks private authors the viewer may not see as "Hidden Puzzler" with no id (PrivateProfileAccess) and reads no
 * event table. Counts are counts of what the viewer is shown.
 */
readonly final class GetPuzzleQa
{
    public const int LIST_PAGE = 20;
    // "Your questions and tips": the player's own entries a page
    public const int MINE_PAGE = 20;
    // Unanswered questions older than this leave the section (the list keeps them)
    public const int SECTION_UNANSWERED_DAYS = 30;

    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The puzzle page's section - ONE statement. A guest (null viewer) reads the anonymous view (guestSectionOf()).
     *
     * `$withPageChecks` (the Q&A page only - the puzzle page's SQL stays as it is): the same statement also answers
     * whether the puzzle takes Q&A at all (`PuzzleQaSection::$puzzleOpen`, the open check the page ran on its own) and,
     * for a signed-in viewer, whether they solved it (`$viewerSolved`, the tip gate's rule) - two statements fewer
     * (docs/features/home-feed/phase-5-puzzle-qa.md "Statement budget")
     */
    public function sectionOf(string $puzzleId, null|string $viewerId, string $language, bool $withPageChecks = false): PuzzleQaSection
    {
        if ($viewerId === null) {
            return $this->guestSectionOf($puzzleId, $language, $withPageChecks);
        }

        $pageChecks = $withPageChecks
            ? ",\n    EXISTS (SELECT 1 FROM open_puzzle) AS puzzle_open,\n    " . PuzzleQaRules::sqlSolved('CAST(:viewer AS UUID)', ':puzzleId') . ' AS viewer_solved'
            : '';

        $columns = $this->columns('e', 'a');
        $shown = $this->shown('e');
        $open = PuzzleQaRules::sqlPuzzleOpen('puzzle');

        $sql = <<<SQL
WITH open_puzzle AS (
    SELECT puzzle.id FROM puzzle WHERE puzzle.id = :puzzleId AND {$open}
),
entries AS (
    SELECT {$columns}
    FROM puzzle_qa_entry e
        INNER JOIN open_puzzle ON open_puzzle.id = e.puzzle_id
        LEFT JOIN player a ON a.id = e.player_id
    WHERE e.puzzle_id = :puzzleId
        AND e.kind IN ('tip', 'question')
        AND {$shown}
)
SELECT
    (SELECT COUNT(t.id) FROM entries t WHERE t.kind = 'tip') AS tips_count,
    (SELECT COUNT(q.id) FROM entries q WHERE q.kind = 'question') AS questions_count,
    (SELECT json_agg(top_tip) FROM (
        SELECT * FROM entries t
        WHERE t.kind = 'tip'
        ORDER BY t.is_own DESC, (t.language = :language) DESC, t.helpful_count DESC, t.created_at DESC, t.id DESC
        LIMIT :shown
    ) top_tip) AS tips,
    (SELECT json_agg(top_question) FROM (
        SELECT * FROM entries q
        WHERE q.kind = 'question'
            AND (q.is_own OR q.answer_count > 0 OR q.created_at >= :unansweredSince)
        ORDER BY (q.is_own AND q.answer_count = 0) DESC, (q.language = :language) DESC, q.last_activity_at DESC, q.id DESC
        LIMIT :shown
    ) top_question) AS questions,
    (SELECT t.id FROM entries t WHERE t.kind = 'tip' AND t.is_own LIMIT 1) AS own_tip_id{$pageChecks}
SQL;

        $row = $this->database->executeQuery($sql, [
            ...$this->parameters($viewerId),
            'puzzleId' => $puzzleId,
            'language' => $language,
            'shown' => PuzzleQaSection::SHOWN,
            'unansweredSince' => $this->clock->now()->modify('-' . self::SECTION_UNANSWERED_DAYS . ' days')->format('Y-m-d H:i:s'),
        ])->fetchAssociative();

        if ($row === false) {
            return new PuzzleQaSection($puzzleId, 0, 0, puzzleOpen: $withPageChecks === false);
        }

        return new PuzzleQaSection(
            puzzleId: $puzzleId,
            tipsCount: self::int($row['tips_count']),
            questionsCount: self::int($row['questions_count']),
            tips: self::entries($row['tips']),
            questions: self::entries($row['questions']),
            ownTipId: is_string($row['own_tip_id']) ? $row['own_tip_id'] : null,
            puzzleOpen: $withPageChecks === false || $row['puzzle_open'] === true,
            viewerSolved: $withPageChecks ? $row['viewer_solved'] === true : null,
        );
    }

    /**
     * One question and its answers for a signed-in viewer. Null for an unknown id, an answer or tip id, or a puzzle that
     * is closed (secret, unapproved). Two statements: the question with its puzzle, the answers.
     */
    public function question(string $questionId, string $viewerId): null|PuzzleQaQuestionPage
    {
        if (Uuid::isValid($questionId) === false) {
            return null;
        }

        $columns = $this->columns('e', 'a');
        $open = PuzzleQaRules::sqlPuzzleOpen('puzzle');
        $notHidden = $this->hiddenPlayers->sqlExclude('e.player_id');
        $solved = PuzzleQaRules::sqlSolved(':viewer', 'puzzle.id');

        /** @var false|array<string, mixed> $row */
        $row = $this->database->executeQuery(<<<SQL
SELECT {$columns},
    NOT (TRUE{$notHidden}) AS is_hidden,
    puzzle.name AS puzzle_name,
    manufacturer.name AS manufacturer_name,
    puzzle.pieces_count,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
    {$solved} AS viewer_solved
FROM puzzle_qa_entry e
    INNER JOIN puzzle ON puzzle.id = e.puzzle_id
    INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
    LEFT JOIN player a ON a.id = e.player_id
WHERE e.id = :questionId
    AND e.kind = 'question'
    AND {$open}
SQL, [...$this->parameters($viewerId), 'questionId' => $questionId])->fetchAssociative();

        if ($row === false) {
            return null;
        }

        $question = PuzzleQaEntryView::fromRow($row);

        // Who wrote a deleted or hidden question is nobody's business: the tombstone carries no author and no text
        if ($question->isDeleted || $question->isHidden) {
            $row['is_masked'] = true;
            $row['content'] = '';
            $question = PuzzleQaEntryView::fromRow($row);
        }

        $answerColumns = $this->columns('e', 'a');
        $shown = $this->shown('e');

        $answers = $this->database->executeQuery(<<<SQL
SELECT {$answerColumns}
FROM puzzle_qa_entry e
    LEFT JOIN player a ON a.id = e.player_id
WHERE e.question_id = :questionId
    AND e.kind = 'answer'
    AND {$shown}
ORDER BY marked_by_asker DESC, solved_it DESC, helpful_count DESC, e.created_at ASC, e.id ASC
SQL, [...$this->parameters($viewerId), 'questionId' => $questionId])->fetchAllAssociative();

        return new PuzzleQaQuestionPage(
            question: $question,
            answers: array_map(PuzzleQaEntryView::fromRow(...), $answers),
            puzzleName: self::string($row['puzzle_name']),
            manufacturerName: self::string($row['manufacturer_name']),
            piecesCount: self::int($row['pieces_count']),
            puzzleImage: is_string($row['puzzle_image']) ? $row['puzzle_image'] : null,
            viewerSolved: (bool) $row['viewer_solved'],
            puzzleImageRatio: is_numeric($row['puzzle_image_ratio']) ? (float) $row['puzzle_image_ratio'] : null,
        );
    }

    /**
     * One tip as the viewer is shown it - null for another kind, and for a tip the viewer is not shown
     */
    public function tip(string $tipId, string $viewerId): null|PuzzleQaEntryView
    {
        if (Uuid::isValid($tipId) === false) {
            return null;
        }

        $columns = $this->columns('e', 'a');
        $shown = $this->shown('e');
        $open = PuzzleQaRules::sqlPuzzleOpen('puzzle');

        $row = $this->database->executeQuery(<<<SQL
SELECT {$columns}
FROM puzzle_qa_entry e
    INNER JOIN puzzle ON puzzle.id = e.puzzle_id
    LEFT JOIN player a ON a.id = e.player_id
WHERE e.id = :tipId
    AND e.kind = 'tip'
    AND {$open}
    AND {$shown}
SQL, [...$this->parameters($viewerId), 'tipId' => $tipId])->fetchAssociative();

        return $row === false ? null : PuzzleQaEntryView::fromRow($row);
    }

    /**
     * The Q&A page's one list (tips or questions), LIST_PAGE a page plus one to tell whether there is more
     *
     * @return list<PuzzleQaEntryView>
     */
    public function list(string $puzzleId, PuzzleQaKind $kind, string $viewerId, string $language, int $offset): array
    {
        $columns = $this->columns('e', 'a');
        $shown = $this->shown('e');
        $open = PuzzleQaRules::sqlPuzzleOpen('puzzle');
        $order = $kind === PuzzleQaKind::Tip
            ? 'e.is_own DESC, (e.language = :language) DESC, e.helpful_count DESC, e.created_at DESC, e.id DESC'
            : '(e.is_own AND e.answer_count = 0) DESC, (e.language = :language) DESC, e.last_activity_at DESC, e.id DESC';

        $rows = $this->database->executeQuery(<<<SQL
SELECT * FROM (
    SELECT {$columns}
    FROM puzzle_qa_entry e
        INNER JOIN puzzle ON puzzle.id = e.puzzle_id
        LEFT JOIN player a ON a.id = e.player_id
    WHERE e.puzzle_id = :puzzleId
        AND e.kind = :kind
        AND {$open}
        AND {$shown}
) e
ORDER BY {$order}
LIMIT :limit OFFSET :offset
SQL, [
            ...$this->parameters($viewerId),
            'puzzleId' => $puzzleId,
            'kind' => $kind->value,
            'language' => $language,
            'limit' => self::LIST_PAGE + 1,
            'offset' => max(0, $offset),
        ])->fetchAllAssociative();

        return array_map(PuzzleQaEntryView::fromRow(...), $rows);
    }

    /**
     * "Your questions and tips" (docs/features/home-feed/phase-5-puzzle-qa.md "Your questions and tips"): the player's own
     * questions, answers and tips, newest first, MINE_PAGE a page plus one to tell whether there is more - ONE statement.
     * Deleted entries are left out (a delete from the page takes the row away), and so is every entry about a puzzle that
     * is closed now (secret, unapproved - rule 1). Rules 3 and 4 do not apply to one's own words (an author always sees
     * them, a shadowed answer too); the counts inside are counts of what the player is shown.
     *
     * @return list<PuzzleQaOwnEntry>
     */
    public function mine(string $playerId, int $offset): array
    {
        $columns = $this->columns('e', 'a');
        $open = PuzzleQaRules::sqlPuzzleOpen('puzzle');

        $rows = $this->database->executeQuery(<<<SQL
SELECT {$columns},
    puzzle.name AS puzzle_name,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image
FROM puzzle_qa_entry e
    INNER JOIN puzzle ON puzzle.id = e.puzzle_id
    LEFT JOIN player a ON a.id = e.player_id
WHERE e.player_id = CAST(:viewer AS UUID)
    AND e.deleted_at IS NULL
    AND {$open}
ORDER BY e.created_at DESC, e.id DESC
LIMIT :limit OFFSET :offset
SQL, [
            ...$this->parameters($playerId),
            'limit' => self::MINE_PAGE + 1,
            'offset' => max(0, $offset),
        ])->fetchAllAssociative();

        return array_map(static fn (array $row): PuzzleQaOwnEntry => new PuzzleQaOwnEntry(
            entry: PuzzleQaEntryView::fromRow($row),
            puzzleName: self::string($row['puzzle_name']),
            puzzleImage: is_string($row['puzzle_image']) ? $row['puzzle_image'] : null,
        ), $rows);
    }

    /**
     * The puzzle page's section for a guest (docs/features/home-feed/phase-5-puzzle-qa.md "As built: the guest view") -
     * ONE statement: the counts of what a guest is shown (PuzzleQaRules::sqlGuestShown()), up to 3 tips (the page's
     * language first, then most Helpful, then newest) and up to 3 answered questions (the page's language first, then the
     * newest activity). The same for every guest of the page.
     */
    public function guestSectionOf(string $puzzleId, string $language, bool $withOpenCheck = false): PuzzleQaSection
    {
        $columns = $this->guestColumns('e');
        $open = PuzzleQaRules::sqlPuzzleOpen('puzzle');
        $shown = PuzzleQaRules::sqlGuestShown('e');
        $openCheck = $withOpenCheck ? ",\n    EXISTS (SELECT 1 FROM open_puzzle) AS puzzle_open" : '';

        $row = $this->database->executeQuery(<<<SQL
WITH open_puzzle AS (
    SELECT puzzle.id FROM puzzle WHERE puzzle.id = :puzzleId AND {$open}
),
entries AS (
    SELECT {$columns}
    FROM puzzle_qa_entry e
        INNER JOIN open_puzzle ON open_puzzle.id = e.puzzle_id
    WHERE e.puzzle_id = :puzzleId
        AND e.kind IN ('tip', 'question')
        AND {$shown}
)
SELECT
    (SELECT COUNT(t.id) FROM entries t WHERE t.kind = 'tip') AS tips_count,
    (SELECT COUNT(q.id) FROM entries q WHERE q.kind = 'question') AS questions_count,
    (SELECT json_agg(top_tip) FROM (
        SELECT * FROM entries t
        WHERE t.kind = 'tip'
        ORDER BY (t.language = :language) DESC, t.helpful_count DESC, t.created_at DESC, t.id DESC
        LIMIT :shown
    ) top_tip) AS tips,
    (SELECT json_agg(top_question) FROM (
        SELECT * FROM entries q
        WHERE q.kind = 'question'
        ORDER BY (q.language = :language) DESC, q.last_activity_at DESC, q.id DESC
        LIMIT :shown
    ) top_question) AS questions{$openCheck}
SQL, [
            'puzzleId' => $puzzleId,
            'language' => $language,
            'shown' => PuzzleQaSection::SHOWN,
            'now' => $this->now(),
        ])->fetchAssociative();

        if ($row === false) {
            return new PuzzleQaSection($puzzleId, 0, 0, isGuest: true, puzzleOpen: $withOpenCheck === false);
        }

        return new PuzzleQaSection(
            puzzleId: $puzzleId,
            tipsCount: self::int($row['tips_count']),
            questionsCount: self::int($row['questions_count']),
            isGuest: true,
            guestTips: self::guestEntries($row['tips']),
            guestQuestions: self::guestEntries($row['questions']),
            puzzleOpen: $withOpenCheck === false || $row['puzzle_open'] === true,
        );
    }

    /**
     * The Q&A page's one list for a guest, LIST_PAGE a page plus one to tell whether there is more - the guest section's
     * rule and order
     *
     * @return list<PuzzleQaGuestEntry>
     */
    public function guestList(string $puzzleId, PuzzleQaKind $kind, string $language, int $offset): array
    {
        $columns = $this->guestColumns('e');
        $open = PuzzleQaRules::sqlPuzzleOpen('puzzle');
        $shown = PuzzleQaRules::sqlGuestShown('e');
        $order = $kind === PuzzleQaKind::Tip
            ? '(e.language = :language) DESC, e.helpful_count DESC, e.created_at DESC, e.id DESC'
            : '(e.language = :language) DESC, e.last_activity_at DESC, e.id DESC';

        $rows = $this->database->executeQuery(<<<SQL
SELECT * FROM (
    SELECT {$columns}
    FROM puzzle_qa_entry e
        INNER JOIN puzzle ON puzzle.id = e.puzzle_id
    WHERE e.puzzle_id = :puzzleId
        AND e.kind = :kind
        AND {$open}
        AND {$shown}
) e
ORDER BY {$order}
LIMIT :limit OFFSET :offset
SQL, [
            'puzzleId' => $puzzleId,
            'kind' => $kind->value,
            'language' => $language,
            'limit' => self::LIST_PAGE + 1,
            'offset' => max(0, $offset),
            'now' => $this->now(),
        ])->fetchAllAssociative();

        return array_map(PuzzleQaGuestEntry::fromRow(...), $rows);
    }

    /**
     * One question as a guest reads it - null unless a guest is shown it (open puzzle, live public asker, at least one
     * answer a guest is shown): an unknown, unanswered, deleted or private one is the same null. Two statements: the
     * question with its puzzle, its answers.
     */
    public function guestQuestion(string $questionId): null|PuzzleQaGuestQuestion
    {
        if (Uuid::isValid($questionId) === false) {
            return null;
        }

        $columns = $this->guestColumns('e');
        $open = PuzzleQaRules::sqlPuzzleOpen('puzzle');
        $shown = PuzzleQaRules::sqlGuestShown('e');

        /** @var false|array<string, mixed> $row */
        $row = $this->database->executeQuery(<<<SQL
SELECT {$columns},
    puzzle.name AS puzzle_name,
    manufacturer.name AS manufacturer_name,
    puzzle.pieces_count,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio
FROM puzzle_qa_entry e
    INNER JOIN puzzle ON puzzle.id = e.puzzle_id
    INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
WHERE e.id = :questionId
    AND e.kind = 'question'
    AND {$open}
    AND {$shown}
SQL, ['questionId' => $questionId, 'now' => $this->now()])->fetchAssociative();

        if ($row === false) {
            return null;
        }

        $answerShown = PuzzleQaRules::sqlGuestAnswerShown('e', 'CAST(:questionId AS UUID)');

        $answers = $this->database->executeQuery(<<<SQL
SELECT {$columns}
FROM puzzle_qa_entry e
WHERE {$answerShown}
ORDER BY marked_by_asker DESC, solved_it DESC, helpful_count DESC, e.created_at ASC, e.id ASC
SQL, ['questionId' => $questionId])->fetchAllAssociative();

        return new PuzzleQaGuestQuestion(
            question: PuzzleQaGuestEntry::fromRow($row),
            answers: array_map(PuzzleQaGuestEntry::fromRow(...), $answers),
            puzzleName: self::string($row['puzzle_name']),
            manufacturerName: self::string($row['manufacturer_name']),
            piecesCount: self::int($row['pieces_count']),
            puzzleImage: is_string($row['puzzle_image']) ? $row['puzzle_image'] : null,
            puzzleImageRatio: is_numeric($row['puzzle_image_ratio']) ? (float) $row['puzzle_image_ratio'] : null,
        );
    }

    /**
     * Is the entry shown to the player (Helpful, report, block by content)? Rules 1-4 with the player's OWN blocks - no
     * session needed. A question's answers need their question live too.
     */
    public function isShownTo(string $entryId, string $playerId): bool
    {
        if (Uuid::isValid($entryId) === false) {
            return false;
        }

        $open = PuzzleQaRules::sqlPuzzleOpen('puzzle');
        $shown = PuzzleQaRules::sqlShown('e', ':viewer', ' AND NOT EXISTS (SELECT 1 FROM user_block own_block WHERE own_block.blocker_id = :viewer AND own_block.blocked_id = e.player_id)');

        return $this->database->executeQuery(<<<SQL
SELECT 1
FROM puzzle_qa_entry e
    INNER JOIN puzzle ON puzzle.id = e.puzzle_id
WHERE e.id = :entryId
    AND {$open}
    AND {$shown}
SQL, ['entryId' => $entryId, 'viewer' => $playerId, 'now' => $this->now()])->fetchOne() !== false;
    }

    /**
     * Report and "Block this puzzler" by entry: shown to the player and not their own
     */
    public function isReportableBy(string $entryId, string $playerId): bool
    {
        return $this->isShownTo($entryId, $playerId) && $this->authorOf($entryId) !== strtolower($playerId);
    }

    /**
     * The author of an entry the player is shown (block by content) - never the player themselves
     */
    public function authorShownTo(string $entryId, string $playerId): null|string
    {
        if ($this->isShownTo($entryId, $playerId) === false) {
            return null;
        }

        $author = $this->authorOf($entryId);

        return $author !== null && $author !== strtolower($playerId) ? $author : null;
    }

    private function authorOf(string $entryId): null|string
    {
        $author = $this->database->executeQuery(
            'SELECT player_id::text FROM puzzle_qa_entry WHERE id = :entryId',
            ['entryId' => $entryId],
        )->fetchOne();

        return is_string($author) ? $author : null;
    }

    /**
     * Where an entry lives now (a merge moves it): its puzzle and, for an answer, its question - for old links and
     * the answers' redirects
     *
     * @return null|array{puzzle_id: string, question_id: null|string, kind: string}
     */
    public function locate(string $entryId): null|array
    {
        if (Uuid::isValid($entryId) === false) {
            return null;
        }

        /** @var false|array{puzzle_id: string, question_id: null|string, kind: string} $row */
        $row = $this->database->executeQuery(
            'SELECT puzzle_id::text AS puzzle_id, question_id::text AS question_id, kind FROM puzzle_qa_entry WHERE id = :entryId',
            ['entryId' => $entryId],
        )->fetchAssociative();

        return $row === false ? null : $row;
    }

    /**
     * The entry's own columns as the viewer is shown them, over `$entry` (puzzle_qa_entry) LEFT JOIN `$author` (player)
     */
    private function columns(string $entry, string $author): string
    {
        $masked = "({$entry}.player_id IS NULL OR ({$entry}.player_id IS DISTINCT FROM CAST(:viewer AS UUID) AND {$this->privateProfileAccess->sqlIsPrivate($author)}))";
        $answerShown = $this->shown('ans');
        $solved = PuzzleQaRules::sqlSolved("{$entry}.player_id", "{$entry}.puzzle_id");

        return <<<SQL
{$entry}.id::text AS id,
    {$entry}.kind,
    {$entry}.puzzle_id::text AS puzzle_id,
    {$entry}.question_id::text AS question_id,
    {$entry}.language,
    {$entry}.content,
    {$entry}.created_at,
    {$entry}.edited_at,
    {$entry}.routed_at,
    {$entry}.deleted_at IS NOT NULL AS is_deleted,
    ({$entry}.player_id = CAST(:viewer AS UUID) IS TRUE) AS is_own,
    {$masked} AS is_masked,
    CASE WHEN {$masked} THEN NULL ELSE {$author}.id::text END AS author_id,
    CASE WHEN {$masked} THEN NULL ELSE {$author}.name END AS author_name,
    CASE WHEN {$masked} THEN NULL ELSE {$author}.code END AS author_code,
    CASE WHEN {$masked} THEN NULL ELSE {$author}.avatar END AS author_avatar,
    CASE WHEN {$masked} THEN NULL ELSE {$author}.country END AS author_country,
    (SELECT COUNT(h.player_id) FROM puzzle_qa_helpful h WHERE h.entry_id = {$entry}.id) AS helpful_count,
    EXISTS (SELECT 1 FROM puzzle_qa_helpful h WHERE h.entry_id = {$entry}.id AND h.player_id = CAST(:viewer AS UUID)) AS marked_by_viewer,
    ({$entry}.kind = 'answer' AND EXISTS (
        SELECT 1 FROM puzzle_qa_helpful h
            INNER JOIN puzzle_qa_entry hq ON hq.id = {$entry}.question_id
        WHERE h.entry_id = {$entry}.id AND h.player_id = hq.player_id
    )) AS marked_by_asker,
    ({$entry}.kind = 'answer' AND {$entry}.player_id IS NOT NULL AND {$solved}) AS solved_it,
    CASE WHEN {$entry}.kind = 'question' THEN (
        SELECT COUNT(ans.id) FROM puzzle_qa_entry ans WHERE ans.question_id = {$entry}.id AND {$answerShown}
    ) ELSE 0 END AS answer_count,
    ({$entry}.kind = 'question' AND EXISTS (
        SELECT 1 FROM puzzle_qa_entry ans
            INNER JOIN puzzle_qa_helpful h ON h.entry_id = ans.id AND h.player_id = {$entry}.player_id
        WHERE ans.question_id = {$entry}.id AND {$answerShown}
    )) AS helped_asker,
    CASE WHEN {$entry}.kind = 'question' THEN GREATEST({$entry}.created_at, (
        SELECT MAX(ans.created_at) FROM puzzle_qa_entry ans WHERE ans.question_id = {$entry}.id AND {$answerShown}
    )) END AS last_activity_at,
    ({$entry}.kind = 'question' AND {$entry}.player_id = CAST(:viewer AS UUID) IS TRUE AND EXISTS (
        SELECT 1 FROM puzzle_question_ask sent WHERE sent.question_id = {$entry}.id
    )) AS was_sent
SQL;
    }

    /**
     * An entry's columns as a guest reads it, over `$entry` (puzzle_qa_entry) - no author, no player id, no time leaves
     * the statement but what orders the rows (created_at, last_activity_at: PuzzleQaGuestEntry has no field for them).
     * Counts of answers are counts of answers a guest is shown.
     */
    private function guestColumns(string $entry): string
    {
        $answerShown = PuzzleQaRules::sqlGuestAnswerShown('ans', "{$entry}.id");
        $solved = PuzzleQaRules::sqlSolved("{$entry}.player_id", "{$entry}.puzzle_id");

        return <<<SQL
{$entry}.id::text AS id,
    {$entry}.kind,
    {$entry}.puzzle_id::text AS puzzle_id,
    {$entry}.language,
    {$entry}.content,
    {$entry}.created_at,
    ({$entry}.edited_at IS NOT NULL) AS is_edited,
    (SELECT COUNT(h.player_id) FROM puzzle_qa_helpful h WHERE h.entry_id = {$entry}.id) AS helpful_count,
    ({$entry}.kind = 'answer' AND EXISTS (
        SELECT 1 FROM puzzle_qa_helpful h
            INNER JOIN puzzle_qa_entry hq ON hq.id = {$entry}.question_id
        WHERE h.entry_id = {$entry}.id AND h.player_id = hq.player_id
    )) AS marked_by_asker,
    ({$entry}.kind = 'answer' AND {$entry}.player_id IS NOT NULL AND {$solved}) AS solved_it,
    CASE WHEN {$entry}.kind = 'question' THEN (
        SELECT COUNT(ans.id) FROM puzzle_qa_entry ans WHERE {$answerShown}
    ) ELSE 0 END AS answer_count,
    ({$entry}.kind = 'question' AND EXISTS (
        SELECT 1 FROM puzzle_qa_entry ans
            INNER JOIN puzzle_qa_helpful h ON h.entry_id = ans.id AND h.player_id = {$entry}.player_id
        WHERE {$answerShown}
    )) AS helped_asker,
    CASE WHEN {$entry}.kind = 'question' THEN GREATEST({$entry}.created_at, (
        SELECT MAX(ans.created_at) FROM puzzle_qa_entry ans WHERE {$answerShown}
    )) END AS last_activity_at
SQL;
    }

    /**
     * Rules 2-4 for the session's viewer (:viewer, may be NULL)
     */
    private function shown(string $entry): string
    {
        return PuzzleQaRules::sqlShown($entry, 'CAST(:viewer AS UUID)', $this->hiddenPlayers->sqlExclude("{$entry}.player_id"));
    }

    /**
     * @return array<string, null|string>
     */
    private function parameters(null|string $viewerId): array
    {
        return ['viewer' => $viewerId, 'now' => $this->now()];
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }

    /**
     * @return list<PuzzleQaEntryView>
     */
    private static function entries(mixed $json): array
    {
        if (is_string($json) === false || $json === '') {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = Json::decode($json, forceArrays: true);

        return array_map(PuzzleQaEntryView::fromRow(...), $rows);
    }

    /**
     * @return list<PuzzleQaGuestEntry>
     */
    private static function guestEntries(mixed $json): array
    {
        if (is_string($json) === false || $json === '') {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = Json::decode($json, forceArrays: true);

        return array_map(PuzzleQaGuestEntry::fromRow(...), $rows);
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function string(mixed $value): string
    {
        assert(is_string($value));

        return $value;
    }
}
