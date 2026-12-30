<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a notification is about - the topics of Settings → Notifications (docs/features/notifications.md "Settings"), one
 * page each. The value is the last part of the page's address, the same in every language. What stands in a topic:
 * NotificationKind.
 */
enum NotificationTopic: string
{
    case Events = 'events';
    case Puzzlers = 'puzzlers';
    case Puzzling = 'puzzling';
    case Puzzles = 'puzzles';
    case News = 'news';

    /**
     * One of our own icons (docs/design-system/icons.md)
     */
    public function icon(): string
    {
        return match ($this) {
            self::Events => 'event',
            self::Puzzlers => 'team',
            self::Puzzling => 'puzzle',
            self::Puzzles => 'box',
            self::News => 'mail',
        };
    }
}
