<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Events;

/**
 * A domain event that says the same about many things at once: what one flush recorded with the same key goes out as one
 * event (DomainEventsSubscriber). Each event ends with a flush of its own, and every flush looks at all rows loaded so far -
 * one event per puzzle made copying 500 puzzles take 18 seconds (docs/features/collections/bulk-actions.md "How long it takes").
 */
interface MergedDomainEvent
{
    public function mergeKey(): string;

    /**
     * @param list<MergedDomainEvent> $others of the same class and key, in the order they were recorded
     */
    public function mergedWith(array $others): self;
}
