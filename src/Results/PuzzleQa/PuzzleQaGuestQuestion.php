<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\PuzzleQa;

/**
 * One answered question as a guest reads it (docs/features/home-feed/phase-5-puzzle-qa.md "As built: the guest view"):
 * the question and the answers a guest is shown (at least one), anonymous - the asker's "This helped" first, then
 * answers by players who solved it, then the rest; each by Helpful, then oldest.
 */
readonly final class PuzzleQaGuestQuestion
{
    /**
     * @param list<PuzzleQaGuestEntry> $answers
     */
    public function __construct(
        public PuzzleQaGuestEntry $question,
        public array $answers,
        public string $puzzleName,
        public string $manufacturerName,
        public int $piecesCount,
        public null|string $puzzleImage,
        public null|float $puzzleImageRatio = null,
    ) {
    }
}
