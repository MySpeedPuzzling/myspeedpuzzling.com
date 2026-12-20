<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\LoungeLock;
use SpeedPuzzling\Web\Value\StageLock;

/**
 * A host's "Thank you" to a guest on the stage, or the withdrawal of an invitation not answered yet (venue-parts.md §3
 * "People on the stage"): off the spotlight, their voice taken back. They stay in the hall. Nothing more for one that
 * is over already (a second click, another host). Under the stage's and the lounge's locks, like AskToStage.
 * `hostPlayerId` null = nobody's click: the guest started solving a round in advance (SignalAdvanceRunMovedHandler).
 */
readonly final class EndStageGuest implements SerializedByLocks
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $inviteId,
        public null|string $hostPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return StageLock::key($this->competitionId);
    }

    public function moreLockKeys(): array
    {
        return [LoungeLock::key($this->scope)];
    }
}
