<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\EscalationSubject;

/**
 * The reviewer left the item's page (docs/features/moderation-presence.md) - the others stop seeing them at once.
 */
readonly final class LeaveModerationItem implements SerializedByLock
{
    public function __construct(
        public EscalationSubject $subject,
        public string $subjectId,
        public string $playerId,
    ) {
    }

    public function lockKey(): string
    {
        return RecordModerationPresence::playerLockKey($this->playerId);
    }
}
