<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\NotificationList;

readonly final class MarkNotificationsAsRead
{
    public function __construct(
        public string $playerId,
        /** Null = everything */
        public null|NotificationList $only = null,
    ) {
    }
}
