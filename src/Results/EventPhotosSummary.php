<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * How many photos an event's Photos page has for this viewer, per tab (docs/features/galleries.md §5.1): Official (the
 * organisers' uploads - E2) and Community (the shared finish photos of the event's results and, from E3, the players'
 * uploads).
 *
 * `$community` counts what this viewer's tab lists - for the event's team the finishes it hid too (its pages);
 * `$hiddenCommunity` how many of those the team hid (0 for anybody else): what others see is shownCommunity().
 *
 * `$official` counts what this viewer's Official tab lists - for anybody but the team only what everybody sees (never a
 * photo held for a reveal, EventPhotosHold); for the team every official photo, `$heldOfficial` of them still held.
 * `$officialForEverybody` / `$officialCovers` (the first ones in the team's order, at most PhotoCollageCard::MAX_PHOTOS)
 * are what everybody sees - the preview card's facts, whoever looks.
 */
readonly final class EventPhotosSummary
{
    /**
     * @param list<string> $officialCovers
     */
    public function __construct(
        public int $official,
        public int $community,
        public int $hiddenCommunity = 0,
        public int $heldOfficial = 0,
        public int $officialForEverybody = 0,
        public array $officialCovers = [],
        // The team's: how many Community uploads wait for a reveal (EventPhotosHold) - 0 for anybody else
        public int $heldCommunity = 0,
    ) {
    }

    public function shownCommunity(): int
    {
        return $this->community - $this->hiddenCommunity;
    }
}
