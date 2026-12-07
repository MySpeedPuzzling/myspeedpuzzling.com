<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * What an event's preview card shows (docs/features/galleries.md §5.3) - the same for whoever asks: the event's name and
 * dates, the covers of its newest Community finishes and how many photos the tab has for a guest.
 */
readonly final class EventPhotosCardFacts
{
    /**
     * @param list<string> $covers newest first, at most PhotoCollageCard::MAX_PHOTOS
     */
    public function __construct(
        public string $competitionId,
        public string $title,
        public null|DateTimeImmutable $dateFrom,
        public null|DateTimeImmutable $dateTo,
        public array $covers,
        public int $count,
    ) {
    }
}
