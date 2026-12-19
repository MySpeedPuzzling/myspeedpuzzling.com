<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;

/**
 * A host's switch of the lounge of `scope` (venue-parts.md §4 "Moderation", block 5): MuteEveryone (every open
 * microphone closed and "Hands only" on), HandsOnly / HandsFree, ChatOpen / ChatSlow / ChatClosed, CloseLounge /
 * ReopenLounge (kept open until the venue's window ends). Logged; under the lounge's lock.
 */
readonly final class ChangeOnlineLounge implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public OnlineModerationActionType $change,
        public string $hostPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
