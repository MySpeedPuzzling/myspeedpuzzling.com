<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Events;

use Ramsey\Uuid\UuidInterface;

readonly final class PuzzleSolved
{
    public function __construct(
        public UuidInterface $puzzleSolvingTimeId,
        public UuidInterface $puzzleId,
        // False for an event's or a spreadsheet's import and a bulk "Mark as solved" backlog - known when the result is
        // built, so Home's feed skips them without a read (QueueFeedEventWhenPuzzleSolved)
        public bool $newsworthy = true,
    ) {
    }
}
