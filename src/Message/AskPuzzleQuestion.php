<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * A question about a puzzle (docs/features/home-feed/phase-5-puzzle-qa.md "Write path"). The controller dispatches
 * RoutePuzzleQuestion (wave 1) right after this one committed. Serialized per asker and puzzle: "one unanswered question
 * per puzzle" is checked before the insert.
 */
readonly final class AskPuzzleQuestion implements SerializedByLock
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
        return 'puzzle-qa-ask:' . strtolower($this->playerId) . ':' . strtolower($this->puzzleId);
    }
}
