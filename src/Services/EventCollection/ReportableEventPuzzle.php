<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventCollection;

use SpeedPuzzling\Web\Exceptions\EventCollectionNotFound;
use SpeedPuzzling\Web\Query\GetEventCollectionPuzzles;

/**
 * What "Report" on a puzzle of an event's collection may be about (docs/features/collections/event-collections.md): an
 * entry the reporter is shown - by its id, so a masked person's too - and never their own. Asked by the page and again by
 * the handler.
 */
readonly final class ReportableEventPuzzle
{
    public function __construct(
        private EventCollectionAccess $eventCollectionAccess,
        private GetEventCollectionPuzzles $getEventCollectionPuzzles,
    ) {
    }

    public function isReportableBy(string $entryId, string $reporterId): bool
    {
        $collectionId = $this->getEventCollectionPuzzles->collectionIdOf($entryId);

        if ($collectionId === null) {
            return false;
        }

        try {
            $collection = $this->eventCollectionAccess->get($collectionId, $reporterId);
        } catch (EventCollectionNotFound) {
            return false;
        }

        return $this->getEventCollectionPuzzles->showsOthersEntry($collection, $entryId);
    }
}
