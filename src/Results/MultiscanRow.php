<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One tray row of the multiscan page, hydrated for rendering
 * (docs/features/multiscan/README.md §7).
 */
readonly final class MultiscanRow
{
    /**
     * @param string $key Identifies the row - one code can have several rows (a code several puzzles share)
     * @param 'resolved'|'ambiguous'|'unknown'|'left_out' $state left_out = unticked in its box
     * @param list<PuzzleOverview> $candidates Ambiguous rows only: the puzzles of the code no other row holds
     * @param array<string, string> $chipParams
     * @param array<string, string> $reasonParams
     * @param null|array{id: string, name: null|string} $moveFrom Move: the collection the puzzle leaves (name null = the system collection)
     * @param list<array{id: string, name: null|string}> $sourceOptions Move: the collections to pick from, for a puzzle several hold
     * @param null|string $boxId The box it was scanned with (MultiscanEntry shows them together)
     * @param list<PuzzleBoxView> $boxes Ambiguous rows only: the boxes the code offers
     * @param bool $undecided Ambiguous rows only: nobody said yet whether the puzzles come in one box
     */
    public function __construct(
        public string $key,
        public string $ean,
        public string $state,
        public null|PuzzleOverview $puzzle,
        public array $candidates,
        public null|string $chip,
        public array $chipParams,
        public bool $eligible,
        public null|string $reason,
        public array $reasonParams,
        public null|array $moveFrom = null,
        public array $sourceOptions = [],
        public null|string $boxId = null,
        public array $boxes = [],
        public bool $undecided = false,
    ) {
    }

    public function isResolved(): bool
    {
        return $this->state === 'resolved' && $this->puzzle !== null;
    }
}
