<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\EventsPage;

/**
 * A publicly visible organization on the events page (docs/features/events-page/README.md "Organizers"): the card the
 * search shows first when the query matches it (index kind `o`, `indexId`), and one of the "Organizers (N)" chip's
 * count. Built from the organizations the occurrences and series statements carry - no statement of its own.
 * `seriesCount` public series, `eventCount` public events - one-time events and editions, the sessions of one counted
 * once (the organizations directory's "events" are its one-time events only).
 */
readonly final class OrganizerCard
{
    public function __construct(
        public int $indexId,
        public string $id,
        public string $name,
        public null|string $shortName,
        public string $url,
        public null|string $logo,
        public null|Place $place,
        public int $eventCount,
        public int $seriesCount,
    ) {
    }
}
