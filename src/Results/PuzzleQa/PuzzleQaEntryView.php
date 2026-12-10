<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\PuzzleQa;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\PuzzleQaEntry;
use SpeedPuzzling\Web\Value\PuzzleQaKind;

/**
 * A question, answer or tip as one viewer is shown it (docs/features/home-feed/phase-5-puzzle-qa.md "What a viewer
 * sees"). A masked author ("Hidden Puzzler" - private and not revealed to the viewer, or a deleted account) carries no
 * id, name, code, avatar or country at all - nothing that could re-identify them reaches the page.
 */
readonly final class PuzzleQaEntryView
{
    public function __construct(
        public string $id,
        public PuzzleQaKind $kind,
        public string $puzzleId,
        public null|string $questionId,
        public string $language,
        public string $content,
        public DateTimeImmutable $createdAt,
        public null|DateTimeImmutable $editedAt,
        public bool $isOwn,
        public bool $isMasked,
        public null|string $authorId,
        public null|string $authorName,
        public null|string $authorCode,
        public null|string $authorAvatar,
        public null|string $authorCountry,
        public int $helpfulCount,
        public bool $markedByViewer,
        // Answers: the asker marked it "This helped"; its author solved the puzzle ("Solved it")
        public bool $markedByAsker = false,
        public bool $solvedIt = false,
        // Questions: answers shown to the viewer, the asker marked one, the newest activity
        public int $answerCount = 0,
        public bool $helpedAsker = false,
        public null|DateTimeImmutable $lastActivityAt = null,
        // The asker's own question: when wave 1 ran, and whether anybody was asked (never who, never how many)
        public null|DateTimeImmutable $routedAt = null,
        public bool $wasSent = false,
        public bool $isDeleted = false,
        public bool $isHidden = false,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $kind = PuzzleQaKind::from(self::string($row['kind']));
        $masked = (bool) $row['is_masked'];

        return new self(
            id: self::string($row['id']),
            kind: $kind,
            puzzleId: self::string($row['puzzle_id']),
            questionId: self::nullableString($row['question_id'] ?? null),
            language: self::string($row['language']),
            content: self::string($row['content']),
            createdAt: new DateTimeImmutable(self::string($row['created_at'])),
            editedAt: self::date($row['edited_at'] ?? null),
            isOwn: (bool) $row['is_own'],
            isMasked: $masked,
            authorId: $masked ? null : self::nullableString($row['author_id'] ?? null),
            authorName: $masked ? null : self::nullableString($row['author_name'] ?? null),
            authorCode: $masked ? null : self::nullableString($row['author_code'] ?? null),
            authorAvatar: $masked ? null : self::nullableString($row['author_avatar'] ?? null),
            authorCountry: $masked ? null : self::nullableString($row['author_country'] ?? null),
            helpfulCount: self::int($row['helpful_count'] ?? 0),
            markedByViewer: (bool) ($row['marked_by_viewer'] ?? false),
            markedByAsker: (bool) ($row['marked_by_asker'] ?? false),
            solvedIt: (bool) ($row['solved_it'] ?? false),
            answerCount: self::int($row['answer_count'] ?? 0),
            helpedAsker: (bool) ($row['helped_asker'] ?? false),
            lastActivityAt: self::date($row['last_activity_at'] ?? null),
            routedAt: self::date($row['routed_at'] ?? null),
            wasSent: (bool) ($row['was_sent'] ?? false),
            isDeleted: (bool) ($row['is_deleted'] ?? false),
            isHidden: (bool) ($row['is_hidden'] ?? false),
        );
    }

    /**
     * The asker's own unanswered question: what happened to it - 'finding' (wave 1 has not run yet), 'sent' or 'nobody'
     */
    public function routingState(): null|string
    {
        if ($this->kind !== PuzzleQaKind::Question || $this->isOwn === false || $this->answerCount > 0) {
            return null;
        }

        if ($this->wasSent) {
            return 'sent';
        }

        return $this->routedAt === null ? 'finding' : 'nobody';
    }

    /**
     * The author's answer is still in its edit window (PuzzleQaEntry::ANSWER_EDIT_WINDOW_MINUTES) - the handler checks
     * again
     */
    public function isAnswerEditableAt(DateTimeImmutable $now): bool
    {
        return $this->kind === PuzzleQaKind::Answer
            && $this->isOwn
            && $now < $this->createdAt->modify('+' . PuzzleQaEntry::ANSWER_EDIT_WINDOW_MINUTES . ' minutes');
    }

    public function isEdited(): bool
    {
        return $this->editedAt !== null;
    }

    private static function string(mixed $value): string
    {
        assert(is_string($value));

        return $value;
    }

    private static function nullableString(mixed $value): null|string
    {
        return is_string($value) ? $value : null;
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function date(mixed $value): null|DateTimeImmutable
    {
        return is_string($value) ? new DateTimeImmutable($value) : null;
    }
}
