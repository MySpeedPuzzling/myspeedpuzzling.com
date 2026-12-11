<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Export;

/**
 * One of the player's own questions, answers or tips in the library export (docs/features/data-export.md "puzzle_qa",
 * docs/features/home-feed/phase-5-puzzle-qa.md): what they wrote, about which puzzle, in which language and when - never
 * another player's id or text. `text` is null once it was erased (30 days after a delete, or a question of a deleted
 * account kept for the answers under it).
 */
readonly final class ExportablePuzzleQaEntry
{
    public const array COLUMNS = ['entry_id', 'kind', 'question_id', 'puzzle_id', 'puzzle_name', 'pieces_count', 'language', 'text', 'written_at', 'edited_at', 'deleted_at', 'deleted_by'];

    public function __construct(
        public string $entryId,
        public string $kind,
        public null|string $questionId,
        public string $puzzleId,
        public string $puzzleName,
        public int $piecesCount,
        public string $language,
        public null|string $text,
        public string $writtenAt,
        public null|string $editedAt,
        public null|string $deletedAt,
        public null|string $deletedBy,
    ) {
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toColumns(): array
    {
        return [
            'entry_id' => $this->entryId,
            'kind' => $this->kind,
            'question_id' => $this->questionId,
            'puzzle_id' => $this->puzzleId,
            'puzzle_name' => $this->puzzleName,
            'pieces_count' => $this->piecesCount,
            'language' => $this->language,
            'text' => $this->text,
            'written_at' => $this->writtenAt,
            'edited_at' => $this->editedAt,
            'deleted_at' => $this->deletedAt,
            'deleted_by' => $this->deletedBy,
        ];
    }
}
