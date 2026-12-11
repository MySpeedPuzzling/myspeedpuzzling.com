<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The owner deletes a hidden result - it never becomes a result. Its tracker only; its photos go after the commit.
 */
readonly final class DeleteHiddenResult implements SerializedByLock
{
    public function __construct(
        public string $hiddenResultId,
        public string $playerId,
    ) {
    }

    public function lockKey(): string
    {
        return SaveHiddenResult::lockKeyOf($this->hiddenResultId);
    }
}
