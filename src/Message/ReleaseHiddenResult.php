<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * Shows a hidden result now: the normal add message with the stored id, then the form's "after the result" steps, then
 * the row goes (docs/features/hidden-results.md §5). Sync - "Show now", the delayed message, the safety-net sweep.
 *
 * Outside a transaction: every write is a message of its own (the add message, FinishHiddenResultRelease,
 * MarkHiddenResultNeedsAttention), each committed on its own. Held under the row's lock, so a sweep and "Show now"
 * never release one row twice.
 */
readonly final class ReleaseHiddenResult implements HandledOutsideTransaction, SerializedByLock
{
    public function __construct(
        public string $hiddenResultId,
        // "Show now" - also before its time; the sweep and the delayed message release only a due row
        public bool $evenIfNotDue = false,
    ) {
    }

    public function lockKey(): string
    {
        return SaveHiddenResult::lockKeyOf($this->hiddenResultId);
    }
}
