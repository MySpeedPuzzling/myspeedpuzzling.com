<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;

/**
 * "Separate boxes, same barcode" about every puzzle of the card. The handler returns whether it closed the merge request.
 */
readonly final class AnswerPuzzleBoxesSeparate implements SerializedByLock
{
    /**
     * @param list<string> $shownPuzzleIds What the moderator had in front of them
     * @param null|string $mergeRequestId The report that these puzzles are one - closed when all of its puzzles are here
     */
    public function __construct(
        public string $suggestionId,
        public string $moderatorId,
        public UuidInterface $separationId,
        public array $shownPuzzleIds,
        public null|string $mergeRequestId = null,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
