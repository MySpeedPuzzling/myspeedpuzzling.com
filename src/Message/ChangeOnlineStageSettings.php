<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StageLock;
use SpeedPuzzling\Web\Value\StageSwitches;

/**
 * A host's "Stage and spectators" card on the Online timing page (venue-parts.md §3 "As built: A0"): the event's three
 * switches as the form sent them. Under the event's StageLock - the Stage's Share reads the switch under it too.
 */
readonly final class ChangeOnlineStageSettings implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $playerId,
        public StageSwitches $switches,
    ) {
    }

    public function lockKey(): string
    {
        return StageLock::key($this->competitionId);
    }
}
