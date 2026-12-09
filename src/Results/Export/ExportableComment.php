<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Export;

/**
 * One of the player's own comments in the library export (docs/features/data-export.md "comments",
 * docs/features/home-feed/phase-4-comments.md): what they wrote, where and when - never another player's id or text.
 */
readonly final class ExportableComment
{
    public const array COLUMNS = ['comment_id', 'written_at', 'edited_at', 'deleted_at', 'is_reply', 'text', 'result_id', 'puzzle_id', 'puzzle_name', 'pieces_count'];

    public function __construct(
        public string $commentId,
        public string $writtenAt,
        public null|string $editedAt,
        public null|string $deletedAt,
        public bool $isReply,
        public string $text,
        public string $resultId,
        public string $puzzleId,
        public string $puzzleName,
        public int $piecesCount,
    ) {
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toColumns(): array
    {
        return [
            'comment_id' => $this->commentId,
            'written_at' => $this->writtenAt,
            'edited_at' => $this->editedAt,
            'deleted_at' => $this->deletedAt,
            'is_reply' => $this->isReply ? 'true' : 'false',
            'text' => $this->text,
            'result_id' => $this->resultId,
            'puzzle_id' => $this->puzzleId,
            'puzzle_name' => $this->puzzleName,
            'pieces_count' => $this->piecesCount,
        ];
    }
}
