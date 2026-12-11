<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\PuzzleQa;

use SpeedPuzzling\Web\Value\PuzzleQaKind;

/**
 * A tip, an answered question or an answer as a guest (no session) reads it (docs/features/home-feed/phase-5-puzzle-qa.md
 * "As built: the guest view"): anonymous - there is no field for an author, a code, an avatar, a link or a time, so no
 * template can print one. Every guest is shown the same thing. The id is only for the question page's link.
 */
readonly final class PuzzleQaGuestEntry
{
    public function __construct(
        public string $id,
        public PuzzleQaKind $kind,
        public string $puzzleId,
        public string $language,
        public string $content,
        public bool $isEdited,
        public int $helpfulCount,
        // Answers: the asker marked it "This helped"; its author solved the puzzle ("a puzzler who solved it")
        public bool $markedByAsker = false,
        public bool $solvedIt = false,
        // Questions: answers a guest is shown, the asker marked one of them
        public int $answerCount = 0,
        public bool $helpedAsker = false,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        assert(is_string($row['id']) && is_string($row['kind']) && is_string($row['puzzle_id']) && is_string($row['language']) && is_string($row['content']));

        return new self(
            id: $row['id'],
            kind: PuzzleQaKind::from($row['kind']),
            puzzleId: $row['puzzle_id'],
            language: $row['language'],
            content: $row['content'],
            isEdited: (bool) $row['is_edited'],
            helpfulCount: is_numeric($row['helpful_count']) ? (int) $row['helpful_count'] : 0,
            markedByAsker: (bool) ($row['marked_by_asker'] ?? false),
            solvedIt: (bool) ($row['solved_it'] ?? false),
            answerCount: is_numeric($row['answer_count'] ?? null) ? (int) $row['answer_count'] : 0,
            helpedAsker: (bool) ($row['helped_asker'] ?? false),
        );
    }
}
