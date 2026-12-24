<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StageLock;
use SpeedPuzzling\Web\Value\StageSwitch;

/**
 * A host's "Stage and spectators" card on the Online timing page (venue-parts.md §3 "As built: A0"): one switch turned on
 * or off - merged into the stored ones under the event's StageLock, so two hosts at once never undo each other's change
 * (the Stage's Share reads the switch under the same lock).
 */
readonly final class ChangeOnlineStageSettings implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $playerId,
        public StageSwitch $switch,
        public bool $on,
    ) {
    }

    public function lockKey(): string
    {
        return StageLock::key($this->competitionId);
    }
}
