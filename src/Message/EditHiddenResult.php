<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\RequiresFreshEntityManagerState;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Edit" of a waiting hidden result - its tracker only (docs/features/hidden-results.md §17): the time (finished) or the
 * pieces placed + total (unfinished), the day, the comment, first try, unboxed. Serialized with the save and the
 * release of the same row, so an edit never races the moment it is shown. A fresh entity manager: the page loaded the
 * row before the lock, and a release committed meanwhile must be read as gone (404), never edited in a stale copy.
 */
readonly final class EditHiddenResult implements SerializedByLock, RequiresFreshEntityManagerState
{
    public function __construct(
        public string $hiddenResultId,
        public string $playerId,
        // Finished: the time ("1:02:03"); unfinished: the total when they finished afterwards, or null
        public null|string $time,
        public null|int $piecesPlaced,
        public null|DateTimeImmutable $finishedAt,
        public null|string $comment,
        public bool $firstAttempt,
        public bool $unboxed,
    ) {
    }

    public function lockKey(): string
    {
        return SaveHiddenResult::lockKeyOf($this->hiddenResultId);
    }
}
