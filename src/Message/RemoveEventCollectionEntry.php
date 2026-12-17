<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A puzzle taken out of an event's collection: one's own at any time, or any by the event's team
 * (docs/features/collections/event-collections.md)
 */
readonly final class RemoveEventCollectionEntry
{
    public function __construct(
        public string $playerId,
        public string $entryId,
    ) {
    }
}
