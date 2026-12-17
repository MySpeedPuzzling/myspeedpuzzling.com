<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use DateTimeZone;

/**
 * One look at the notifications (docs/features/notifications.md "New and seen", "The headings"): when it began - what
 * was read since is still shown as new - and the reader's own days.
 */
final readonly class NotificationLook
{
    /** The reader's midnight before the look began - a list left open over midnight goes on in its own order */
    public DateTimeImmutable $today;

    public function __construct(
        public DateTimeImmutable $since,
        public DateTimeZone $zone,
    ) {
        $this->today = $since->setTimezone($zone)->setTime(0, 0);
    }

    public function isNew(null|DateTimeImmutable $readAt): bool
    {
        return $readAt === null || $readAt >= $this->since;
    }

    public function sectionOf(bool $isFinish, null|DateTimeImmutable $readAt, DateTimeImmutable $notifiedAt): NotificationSection
    {
        $isNew = $this->isNew($readAt);

        return match (true) {
            // The same two rules pick the page in SQL (GetNotifications::firstOfTheLook())
            $isFinish === false && ($isNew || $notifiedAt >= $this->today) => NotificationSection::ForYou,
            $isFinish && $isNew => NotificationSection::NewFinishes,
            default => $this->daysOf($notifiedAt),
        };
    }

    /**
     * Where a finish belongs once it was seen
     */
    public function daysOf(DateTimeImmutable $notifiedAt): NotificationSection
    {
        return match (true) {
            $notifiedAt >= $this->today => NotificationSection::Today,
            $notifiedAt >= $this->today->modify('-6 days') => NotificationSection::ThisWeek,
            default => NotificationSection::Earlier,
        };
    }

    public function dayOf(DateTimeImmutable $at): string
    {
        return $at->setTimezone($this->zone)->format('Y-m-d');
    }
}
