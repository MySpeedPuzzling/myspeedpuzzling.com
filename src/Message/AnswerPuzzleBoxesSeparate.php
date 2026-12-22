<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;

/**
 * "Separate boxes, same barcode" about every puzzle of the card.
 */
readonly final class AnswerPuzzleBoxesSeparate implements SerializedByLock
{
    public function __construct(
        public string $suggestionId,
        public string $moderatorId,
        public UuidInterface $separationId,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
