<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\PuzzleChess;

use DateTimeImmutable;

/**
 * A kept game as one of the people who played it reads it. Side 0 is blue, side 1 is amber
 */
readonly final class KeptPuzzleChessGame
{
    /**
     * @param array{non-empty-list<PuzzleChessPersonInGame>, non-empty-list<PuzzleChessPersonInGame>} $sides
     * @param array{int, int} $seconds
     */
    public function __construct(
        public string $gameId,
        public DateTimeImmutable $startedAt,
        public DateTimeImmutable $endedAt,
        public array $sides,
        public array $seconds,
        // null for a tie
        public null|int $winner,
        public int $readersSide,
        // Whoever kept it deletes it, everybody else leaves it
        public bool $isKeptByReader,
        public null|PuzzleChessPuzzle $puzzle,
        // There is a puzzle and its name is still a secret for the reader: do not ask which one it was
        public bool $isPuzzleSecret,
        public null|string $solvedTimeId,
    ) {
    }
}
