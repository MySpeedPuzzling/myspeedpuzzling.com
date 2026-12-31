<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The three ways we tell a player something (docs/features/notifications.md "Settings")
 */
enum NotificationWay: string
{
    case Bell = 'bell';
    case Phone = 'phone';
    case Email = 'email';

    /**
     * Read by _icon_named.html.twig
     */
    public function icon(): string
    {
        return match ($this) {
            self::Bell => 'bell',
            self::Phone => 'bi-phone',
            self::Email => 'mail',
        };
    }
}
