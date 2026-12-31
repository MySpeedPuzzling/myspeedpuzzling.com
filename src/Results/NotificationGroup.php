<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\NotificationLook;

/**
 * One row of the notifications list: a notification, or several folded together, the newest first: one puzzler's finishes of one
 * day, or the applause of a heading and month ($fold)
 */
final readonly class NotificationGroup
{
    public PlayerNotification $first;
    public bool $isFold;

    /** @var list<string> the puzzles of a fold, one solved twice as "Rolling Hills ×2" */
    public array $puzzleNames;

    /**
     * @param non-empty-list<PlayerNotification> $notifications
     */
    public function __construct(
        public array $notifications,
        public null|NotificationFold $fold = null,
    ) {
        $this->first = $notifications[0];
        $this->isFold = count($notifications) > 1;

        $times = array_count_values(array_filter(
            array_map(static fn (PlayerNotification $notification): null|string => $notification->puzzleName, $notifications),
            is_string(...),
        ));
        $names = [];
        foreach ($times as $name => $count) {
            // Two people faster on one puzzle: ×2 would say that it was solved twice
            $names[] = $count > 1 && $fold?->isApplause() !== false ? "{$name} ×{$count}" : (string) $name;
        }
        $this->puzzleNames = $names;
    }

    public function countNew(NotificationLook $look): int
    {
        // What a big fold did not bring along counts too
        return $this->fold->new ?? count(array_filter($this->notifications, static fn (PlayerNotification $notification): bool => $look->isNew($notification->readAt)));
    }
}
