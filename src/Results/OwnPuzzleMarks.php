<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What the disc on a puzzle's picture needs (puzzle/_row_mark.html.twig), for a few puzzles: solved by the viewer, wished for
 * by them. The two questions of UserPuzzleStatuses under the same names, so the shared row takes either.
 */
readonly final class OwnPuzzleMarks
{
    /**
     * @param list<string> $solved
     * @param list<string> $wished
     */
    public function __construct(
        private array $solved,
        private array $wished,
    ) {
    }

    public static function none(): self
    {
        return new self([], []);
    }

    public function isSolved(string $puzzleId): bool
    {
        return in_array($puzzleId, $this->solved, true);
    }

    public function isWished(string $puzzleId): bool
    {
        return in_array($puzzleId, $this->wished, true);
    }
}
