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

    /** @var list<string> the puzzles of a fold, one solved twice as "Rolling Hills ×2" */
    public array $puzzleNames;

    /**
     * @param non-empty-list<PlayerNotification> $notifications
     */
    public function __construct(
        public array $notifications,
    ) {
        $this->first = $notifications[0];
        $this->isFold = count($notifications) > 1;

        $times = array_count_values(array_filter(
            array_map(static fn (PlayerNotification $notification): null|string => $notification->puzzleName, $notifications),
            is_string(...),
        ));
        $names = [];
        foreach ($times as $name => $count) {
            $names[] = $count > 1 ? "{$name} ×{$count}" : (string) $name;
        }
        $this->puzzleNames = $names;
    }
}
