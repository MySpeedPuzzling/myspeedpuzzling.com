<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;

/**
 * The nightly job: cards for barcodes several puzzles share where a name or the photo of the box says there are more
 * inside, and cards with nothing left to decide closed. Run twice, the second run changes nothing.
 */
readonly final class DetectPuzzleBoxSuggestions implements SerializedByLock
{
    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
