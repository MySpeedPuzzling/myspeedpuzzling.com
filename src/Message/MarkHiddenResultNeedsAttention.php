<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\HiddenResultFailure;

/**
 * The release was refused for good: the row waits for its owner, who is told once (bell).
 */
readonly final class MarkHiddenResultNeedsAttention implements SerializedByLock
{
    public function __construct(
        public string $hiddenResultId,
        public HiddenResultFailure $failure,
    ) {
    }

    public function lockKey(): string
    {
        return SaveHiddenResult::lockKeyOf($this->hiddenResultId);
    }
}
