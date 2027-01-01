<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * What was sent is no finished game that can be kept. The reason is a word for us, no sentence for the player
 */
final class PuzzleChessGameRefused extends \Exception
{
    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct(sprintf('The game of puzzle chess cannot be kept: %s.', $reason));
    }
}
