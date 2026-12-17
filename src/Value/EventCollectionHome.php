<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\EventCollection;

/**
 * Whose collection it is: one event (a one-time event or a date of a series) or a whole series
 * (docs/features/collections/event-collections.md).
 */
readonly final class EventCollectionHome
{
    private function __construct(
        public null|string $competitionId,
        public null|string $seriesId,
    ) {
    }

    public static function competition(string $competitionId): self
    {
        return new self(strtolower($competitionId), null);
    }

    public static function series(string $seriesId): self
    {
        return new self(null, strtolower($seriesId));
    }

    public static function of(EventCollection $collection): self
    {
        return $collection->series !== null
            ? self::series($collection->series->id->toString())
            : self::competition((string) $collection->competition?->id->toString());
    }

    public function key(): string
    {
        return $this->seriesId !== null ? 'series-' . $this->seriesId : 'event-' . $this->competitionId;
    }
}
