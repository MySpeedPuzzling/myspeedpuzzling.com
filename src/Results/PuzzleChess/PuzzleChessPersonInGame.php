<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\PuzzleChess;

/**
 * Somebody who played, as the reader may see them
 */
readonly final class PuzzleChessPersonInGame
{
    public function __construct(
        // null: "another puzzler". Nobody was written down, or the reader may not see who it is
        public null|string $name,
        // null for a typed name and for everybody without a name
        public null|string $playerId,
        public bool $isReader,
    ) {
    }
}
