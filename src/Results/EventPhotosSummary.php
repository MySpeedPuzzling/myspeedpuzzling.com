<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * How many photos an event's Photos page has for this viewer, per tab (docs/features/galleries.md §5.1): Official (the
 * organisers' uploads - E2; none can exist before) and Community (the shared finish photos of the event's results;
 * uploads come with E3).
 *
 * `$community` counts what this viewer's tab lists - for the event's team the finishes it hid too (its pages);
 * `$hiddenCommunity` how many of those the team hid (0 for anybody else): what others see is shownCommunity().
 */
readonly final class EventPhotosSummary
{
    public function __construct(
        public int $official,
        public int $community,
        public int $hiddenCommunity = 0,
    ) {
    }

    public function shownCommunity(): int
    {
        return $this->community - $this->hiddenCommunity;
    }
}
