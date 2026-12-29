<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What the merge review needs for "Keep the other one as the box picture": the box pictures the puzzles have now
 * (docs/features/puzzle-pictures.md, "Merges").
 */
readonly final class MergeBoxPictures
{
    /**
     * @param list<string> $puzzleIds Every puzzle of the merge, in the order the merge takes them
     * @param array<string, string> $paths Puzzle id => the path of its box picture, for those that have one
     */
    public function __construct(
        private array $puzzleIds,
        private array $paths,
    ) {
    }

    /**
     * The box picture the merged puzzle would have without a choice: of the puzzle that stays, else the first one of the
     * others (MergedPuzzlePictures).
     */
    public function withoutAChoice(string $survivorId): null|string
    {
        foreach ([$survivorId, ...$this->puzzleIds] as $puzzleId) {
            if (isset($this->paths[$puzzleId])) {
                return $this->paths[$puzzleId];
            }
        }

        return null;
    }

    /**
     * That one is of the puzzle that stays: it goes to the history when another picture takes its place. One of another
     * puzzle becomes a further picture.
     */
    public function isOfTheSurvivor(string $survivorId): bool
    {
        return isset($this->paths[$survivorId]);
    }

    /**
     * @return array<string, string> Puzzle id => path, '' for none - what the page showed, for every puzzle
     */
    public function shown(): array
    {
        $shown = [];

        foreach ($this->puzzleIds as $puzzleId) {
            $shown[$puzzleId] = $this->paths[$puzzleId] ?? '';
        }

        return $shown;
    }
}
