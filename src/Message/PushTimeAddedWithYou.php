<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;

/**
 * Everybody else in a pair or team result somebody saved, each with their bell row (NotificationType::TimeAddedWithYou). The rows
 * are inserted with SQL, so their push is asked for here rather than by NotificationCreated.
 */
readonly final class PushTimeAddedWithYou
{
    /**
     * @param array<string, string> $notificationIds player id => the id of their bell row
     * @param bool $wasHidden the result was hidden and is shown now: news of today, whatever its own day
     */
    public function __construct(
        public UuidInterface $solvingTimeId,
        public array $notificationIds,
        public bool $wasHidden = false,
    ) {
    }
}
