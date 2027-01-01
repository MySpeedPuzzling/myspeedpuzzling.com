<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;

/**
 * The measured time goes, puzzle, name and people stay: a new stopwatch that does not run yet takes the place of the old one.
 * It has a new id, so a tap of the old one that is still on its way changes nothing in it
 */
readonly final class SetStopwatchBackToZero
{
    public function __construct(
        public UuidInterface $stopwatchId,
        public UuidInterface $newStopwatchId,
        public string $userId,
    ) {
    }
}
