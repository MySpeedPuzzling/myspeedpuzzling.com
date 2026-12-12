<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * A release that revealed its puzzle and then did not show the result (refused, waiting for a round, an exception):
 * the puzzle is hidden again and the row owns it again (docs/features/hidden-results.md §18) - never public without
 * its result.
 */
readonly final class KeepPuzzleOfHiddenResultSecret implements SerializedByLock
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
