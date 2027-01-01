<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\PuzzleChess;

/**
 * "3 : 2" with somebody they played one against one. Only for an account the reader may see: two typed names may be two people, and
 * "another puzzler" says nothing about who it was. A tie counts for nobody, a team has no score
 */
readonly final class PuzzleChessScore
{
    public function __construct(
        public string $name,
        public int $mine,
        public int $theirs,
    ) {
    }
}
