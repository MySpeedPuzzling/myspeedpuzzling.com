<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StageLock;

/**
 * A host marks one slide "Not before the start" or takes the mark off (venue-parts.md §3) - one slide and the wanted
 * state, never a list: a host's click from an older view sets what that host meant and nothing else. Under StageLock.
 */
readonly final class HoldOnlineSlide implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $playerId,
        public string $slideId,
        public bool $held,
    ) {
    }

    public function lockKey(): string
    {
        return StageLock::key($this->competitionId);
    }
}
