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
        // The winner had more time left: by how much one side was faster says nothing then
        public bool $wasTimeUp = false,
        // Somebody beside the reader can be written down in the result
        public bool $canBeSolved = true,
        // Everybody with an account is in the result made of it. Not somebody with a block, or taken out of it later
        public bool $isInSolvedOfAll = false,
    ) {
    }

    /**
     * By how much the winner was faster, of the seconds people read (words.js says it the same way). Null when that did not decide
     */
    public function leadSeconds(): null|int
    {
        return $this->winner === null || $this->wasTimeUp ? null : abs($this->seconds[0] - $this->seconds[1]);
    }

    /**
     * 7:12, 1:02:45, as the page of the game writes it (words.js)
     */
    public static function clock(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);

        return $hours > 0
            ? sprintf('%d:%02d:%02d', $hours, intdiv($seconds, 60) % 60, $seconds % 60)
            : sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    /**
     * Who sees the game, in the words of its page: the reader alone, with the one named here, or null for "only who played". A person
     * without a name may be a private one who sees it too, so nothing is said about them
     *
     * @return null|array{isAlone: bool, with: null|string}
     */
    public function readers(): null|array
    {
        $others = $this->others();

        if (array_all($others, static fn (PuzzleChessPersonInGame $person): bool => $person->name !== null && $person->playerId === null)) {
            return ['isAlone' => true, 'with' => null];
        }

        return count($others) === 1 && $others[0]->playerId !== null ? ['isAlone' => false, 'with' => $others[0]->name] : null;
    }

    /**
     * @return list<PuzzleChessPersonInGame>
     */
    public function others(): array
    {
        return array_values(array_filter([...$this->sides[0], ...$this->sides[1]], static fn (PuzzleChessPersonInGame $person): bool => $person->isReader === false));
    }
}
