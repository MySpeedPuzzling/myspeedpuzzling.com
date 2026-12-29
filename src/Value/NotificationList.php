<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The two lists behind the bell (docs/features/notifications.md "Two lists"): news about the reader, and the times of
 * the puzzlers they follow, which the first one holds as a single line.
 */
enum NotificationList: string
{
    case AboutYou = 'you';
    case FollowedTimes = 'times';

    /**
     * Its rows in SQL. The type as a literal, or `custom_notification_unread_about_you` does not fit the query
     */
    public function sql(string $type): string
    {
        return $type . ($this === self::FollowedTimes ? ' = ' : ' <> ') . "'" . NotificationType::SubscribedPlayerAddedTime->value . "'";
    }
}
