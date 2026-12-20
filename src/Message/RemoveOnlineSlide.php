<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StageLock;

/**
 * A host deletes a slide (venue-parts.md §3) - off the stage at once where it was on air; its file goes with the daily
 * PruneOnlineSlides (never inside the transaction: a rollback would keep a row without its picture). Under StageLock.
 */
readonly final class RemoveOnlineSlide implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $playerId,
        public string $slideId,
    ) {
    }

    public function lockKey(): string
    {
        return StageLock::key($this->competitionId);
    }
}
