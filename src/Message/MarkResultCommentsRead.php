<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The thread of a result was in view for the player (docs/features/home-feed/phase-4-comments.md "Unread mark"): their
 * read mark moves to now and their bell rows of that thread are read. Serialized per result with the comments' key, so
 * a beacon and the player's own comment never both create the mark.
 */
readonly final class MarkResultCommentsRead implements SerializedByLock
{
    public function __construct(
        public string $playerId,
        public string $solvingTimeId,
    ) {
    }

    public function lockKey(): string
    {
        return 'result-social:' . strtolower($this->solvingTimeId);
    }
}
