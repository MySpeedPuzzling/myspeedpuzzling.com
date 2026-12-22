<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;

/**
 * "The same puzzle twice" - the picked puzzles go to the merge review, the rest of the card stays to be answered.
 */
readonly final class AnswerPuzzlesAreTheSame implements SerializedByLock
{
    /**
     * @param list<string> $puzzleIds
     */
    public function __construct(
        public string $suggestionId,
        public string $moderatorId,
        public array $puzzleIds,
        public string $mergeRequestId,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
