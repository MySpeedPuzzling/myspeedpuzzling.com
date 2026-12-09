<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Export;

/**
 * One of the player's own reactions in the library export (docs/features/data-export.md "reactions",
 * docs/features/home-feed/phase-3-reactions-share.md): what they reacted to and when - never another player's id.
 */
readonly final class ExportableReaction
{
    public const array COLUMNS = ['kind', 'reacted_at', 'result_id', 'puzzle_id', 'puzzle_name', 'brand_name', 'pieces_count'];

    public function __construct(
        public string $kind,
        public string $reactedAt,
        public string $resultId,
        public string $puzzleId,
        public string $puzzleName,
        public null|string $brandName,
        public int $piecesCount,
    ) {
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toColumns(): array
    {
        return [
            'kind' => $this->kind,
            'reacted_at' => $this->reactedAt,
            'result_id' => $this->resultId,
            'puzzle_id' => $this->puzzleId,
            'puzzle_name' => $this->puzzleName,
            'brand_name' => $this->brandName,
            'pieces_count' => $this->piecesCount,
        ];
    }
}
