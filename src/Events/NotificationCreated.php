<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Events;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\NotificationType;

/**
 * A bell notification was created - its push goes out from here (docs/features/mobile-apps/push-notifications.md).
 * Not for the followed-player times, which are inserted in bulk with SQL: NotifyWhenPuzzleSolved asks for their push
 * itself (PushFollowedPlayerTime).
 */
readonly final class NotificationCreated
{
    public function __construct(
        public UuidInterface $notificationId,
        public UuidInterface $playerId,
        public NotificationType $type,
    ) {
    }
}
