<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * A comment (or a reply) on a result (docs/features/home-feed/phase-4-comments.md "Write path"). Serialized per result
 * with the reactions' key, so two comments at once see each other's bell row.
 */
readonly final class AddResultComment implements SerializedByLock
{
    public function __construct(
        public string $commentId,
        public string $playerId,
        public string $solvingTimeId,
        public null|string $parentId,
        public string $text,
    ) {
    }

    public function lockKey(): string
    {
        return 'result-social:' . strtolower($this->solvingTimeId);
    }
}
