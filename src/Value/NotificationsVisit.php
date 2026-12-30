<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One request for the page of either list behind the bell (NotificationsPage::visit())
 */
final readonly class NotificationsVisit
{
    /**
     * @param int $offset of a "Show more"
     * @param bool $isMore the next rows into their frame: the first answer has marked everything read already
     * @param bool $isLook somebody looks at the page: a prefetch and "Show more" mark nothing read
     * @param bool $goesOn the look began with an earlier request: what was read since is still new
     * @param null|NotificationsSitting $sitting the one that goes on
     */
    public function __construct(
        public string $playerId,
        public \DateTimeImmutable $now,
        public int $offset,
        public bool $isMore,
        public bool $isLook,
        public bool $goesOn,
        public NotificationLook $look,
        public null|NotificationsSitting $sitting,
    ) {
    }
}
