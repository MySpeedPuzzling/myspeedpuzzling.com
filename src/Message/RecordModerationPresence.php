<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\EscalationSubject;

/**
 * The heartbeat of an open review page (docs/features/moderation-presence.md): the reviewer has the item open right now.
 */
readonly final class RecordModerationPresence implements SerializedByLock
{
    public function __construct(
        public EscalationSubject $subject,
        public string $subjectId,
        public string $playerId,
    ) {
    }

    /**
     * Two tabs of one reviewer beating at once must not both insert the row
     */
    public function lockKey(): string
    {
        return self::playerLockKey($this->playerId);
    }

    public static function playerLockKey(string $playerId): string
    {
        return 'moderation-presence-' . strtolower($playerId);
    }
}
