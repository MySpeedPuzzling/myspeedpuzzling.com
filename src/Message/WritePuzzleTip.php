<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * A player's tip on a puzzle they solved - creates it, or changes their live one (one tip per player and puzzle).
 */
readonly final class WritePuzzleTip implements SerializedByLock
{
    public function __construct(
        public string $entryId,
        public string $playerId,
        public string $puzzleId,
        public string $text,
        public string $language,
    ) {
    }

    public function lockKey(): string
    {
        return 'puzzle-qa-tip:' . strtolower($this->playerId) . ':' . strtolower($this->puzzleId);
    }
}
