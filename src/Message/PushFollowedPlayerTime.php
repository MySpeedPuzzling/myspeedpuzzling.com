<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;

/**
 * The followers NotifyWhenPuzzleSolved notified about a time, a member of the group only when they follow somebody in it - their bell rows are inserted in bulk with SQL, so their
 * push is asked for here rather than by NotificationCreated. Only followers who turned the category on get it.
 */
readonly final class PushFollowedPlayerTime
{
    /**
     * @param list<string> $playerIds
     */
    public function __construct(
        public UuidInterface $solvingTimeId,
        public array $playerIds,
    ) {
    }
}
