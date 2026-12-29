<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * A coming event of the organiser a display can be copied to ("Use at another event", displays.md).
 */
readonly final class EventForADisplay
{
    public function __construct(
        public string $competitionId,
        public string $name,
        public null|string $seriesName,
        public null|DateTimeImmutable $dateFrom,
        public bool $isDraft,
        // It has the most displays an event can have
        public bool $isFull,
        // The id the copy gets there - the same button pressed twice makes one display
        public string $copyId,
    ) {
    }
}
