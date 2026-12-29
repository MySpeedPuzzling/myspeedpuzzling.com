<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * "7 new times from people you follow", the one line for them in the bell (docs/features/notifications.md "The line")
 */
final readonly class FollowedTimesLine
{
    /**
     * @param int $new counted up to GetNotifications::BADGE_CAP; 0 = the line only leads to the older ones
     * @param bool $isUnseen with the dot of a new row: not opened yet in this sitting
     * @param list<FollowedTimesPerson> $people of the newest new ones, only whom the reader may see
     */
    public function __construct(
        public int $new,
        public bool $isCapped,
        public bool $isUnseen,
        public array $people,
    ) {
    }
}
