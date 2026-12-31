<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Something changed at your event" (docs/features/event-changed.md), every five minutes, right after SendEventReminders. Two
 * at once would tell everybody twice.
 */
readonly final class TellEventChanges implements SerializedByLock
{
    public function lockKey(): string
    {
        return 'tell-event-changes';
    }
}
