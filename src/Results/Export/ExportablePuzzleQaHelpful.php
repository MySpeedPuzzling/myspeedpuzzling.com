<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Export;

/**
 * One of the player's own Helpful marks in the library export (docs/features/data-export.md "puzzle_qa_helpful"): which
 * answer or tip they marked (its id and kind), its puzzle and when - never the other player's id, name or text.
 */
readonly final class ExportablePuzzleQaHelpful
{
    public const array COLUMNS = ['entry_id', 'entry_kind', 'puzzle_id', 'puzzle_name', 'pieces_count', 'marked_at'];

    public function __construct(
        public string $entryId,
        public string $entryKind,
        public string $puzzleId,
        public string $puzzleName,
        public int $piecesCount,
        public string $markedAt,
    ) {
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toColumns(): array
    {
        return [
            'entry_id' => $this->entryId,
            'entry_kind' => $this->entryKind,
            'puzzle_id' => $this->puzzleId,
            'puzzle_name' => $this->puzzleName,
            'pieces_count' => $this->piecesCount,
            'marked_at' => $this->markedAt,
        ];
    }
}
