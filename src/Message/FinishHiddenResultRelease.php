<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The hidden result is a result now: the waiting row goes and its owner gets the bell "now shown" - in one transaction,
 * so a retried release never tells twice.
 */
readonly final class FinishHiddenResultRelease implements SerializedByLock
{
    public function __construct(
        public string $hiddenResultId,
        // The result it became - its own id, or the one a resend found saved already
        public string $solvingTimeId,
    ) {
    }

    public function lockKey(): string
    {
        return SaveHiddenResult::lockKeyOf($this->hiddenResultId);
    }
}
