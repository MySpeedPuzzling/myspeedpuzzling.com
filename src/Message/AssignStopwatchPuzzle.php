<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;

/**
 * "Which puzzle is this?" on a stopwatch not saved yet - null takes the puzzle off
 */
readonly final class AssignStopwatchPuzzle
{
    public function __construct(
        public UuidInterface $stopwatchId,
        public string $userId,
        public null|string $puzzleId,
    ) {
    }
}
