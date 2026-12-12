<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The release of a row that owns its puzzle's secrecy (docs/features/hidden-results.md §18): the puzzle comes out
 * right before the result is added - only the dates the row kept, a round keeping it secret re-syncs its own. Its own
 * transaction, so the add's check reads it; any outcome but a shown result hides it again
 * (KeepPuzzleOfHiddenResultSecret).
 */
readonly final class RevealPuzzleOfHiddenResult implements SerializedByLock
{
    public function __construct(
        public string $hiddenResultId,
    ) {
    }

    public function lockKey(): string
    {
        return SaveHiddenResult::lockKeyOf($this->hiddenResultId);
    }
}
