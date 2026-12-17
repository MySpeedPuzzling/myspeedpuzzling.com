<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One row of the notifications list: a notification, or one puzzler's finishes of one day folded together (newest first)
 */
final readonly class NotificationGroup
{
    public PlayerNotification $first;
    public bool $isFold;

    /**
     * @param non-empty-list<PlayerNotification> $notifications
     */
    public function __construct(
        public array $notifications,
    ) {
        $this->first = $notifications[0];
        $this->isFold = count($notifications) > 1;
    }
}
