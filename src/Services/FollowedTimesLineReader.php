<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Results\FollowedTimesLine;
use SpeedPuzzling\Web\Value\NotificationList;
use SpeedPuzzling\Web\Value\NotificationLook;

/**
 * The one line of the bell for the times of followed puzzlers (docs/features/notifications.md "The line"), on the page and
 * in the dropdown. Read before they are marked read: a look that begins now counts the unread ones alone, which their
 * index finds at once, while a look that goes on has to go through all of the reader's.
 */
final readonly class FollowedTimesLineReader
{
    public function __construct(
        private GetNotifications $getNotifications,
    ) {
    }

    /**
     * @param bool $goesOn the look began with an earlier request
     * @param bool $hasUnread BellCount::$finishes
     * @param bool $wasOpened the reader has been to the list in this sitting: only what came in since is still new to them
     * @return null|FollowedTimesLine null when there is no time to lead to, not even an old one
     */
    public function read(string $playerId, NotificationLook $look, bool $goesOn, bool $hasUnread, bool $wasOpened = false): null|FollowedTimesLine
    {
        $new = match (true) {
            $goesOn => $this->getNotifications->countNewSince($playerId, $look->since, NotificationList::FollowedTimes),
            $hasUnread => $this->getNotifications->countUnreadForPlayer($playerId, NotificationList::FollowedTimes),
            default => 0,
        };

        if ($new === 0) {
            return $this->getNotifications->hasFollowedTimes($playerId) ? new FollowedTimesLine(0, false, false, []) : null;
        }

        return new FollowedTimesLine(
            $new,
            $new >= GetNotifications::BADGE_CAP,
            isUnseen: $wasOpened === false || $hasUnread,
            people: $this->getNotifications->peopleOfNewFollowedTimes($playerId, $look),
        );
    }
}
