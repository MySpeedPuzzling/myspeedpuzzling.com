<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventCollection;

use SpeedPuzzling\Web\Query\GetEventCollectionPuzzles;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Results\CompetitionSeriesOverview;
use SpeedPuzzling\Web\Results\EventCollection\EventCollectionSection;
use SpeedPuzzling\Web\Results\EventCollection\EventCollectionView;

/**
 * The section of an event's collection on its page (docs/features/collections/event-collections.md "On the event page").
 * Whether there is one rides on the page's own statement (CompetitionEvent::$hasEventCollection), so a page without a
 * collection reads nothing here; one with it runs two statements, whatever it holds.
 */
readonly final class EventCollectionOnPage
{
    // A taste of it - the whole list has its own page
    public const int SHOWN = 6;

    public function __construct(
        private EventCollectionAccess $eventCollectionAccess,
        private GetEventCollectionPuzzles $getEventCollectionPuzzles,
    ) {
    }

    public function ofEvent(CompetitionEvent $event, null|string $viewerId): null|EventCollectionSection
    {
        if ($event->hasEventCollection === false) {
            return null;
        }

        return $this->section($this->eventCollectionAccess->onEvent($event->id, $viewerId), $event->id);
    }

    public function ofSeries(CompetitionSeriesOverview $series, null|string $viewerId): null|EventCollectionSection
    {
        if ($series->hasEventCollection === false) {
            return null;
        }

        return $this->section($this->eventCollectionAccess->onSeries($series->id, $viewerId), null);
    }

    /**
     * An empty one is only for who can do something about it
     */
    private function section(null|EventCollectionView $collection, null|string $competitionId): null|EventCollectionSection
    {
        if ($collection === null) {
            return null;
        }

        $puzzles = $this->getEventCollectionPuzzles->newest($collection, self::SHOWN, $competitionId);

        if ($puzzles->total === 0 && $collection->canAdd() === false && $collection->canAddOnceGoing() === false) {
            return null;
        }

        return new EventCollectionSection($collection, $puzzles);
    }
}
