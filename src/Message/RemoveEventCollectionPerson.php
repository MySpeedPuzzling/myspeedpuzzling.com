<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Takes somebody off the "Chosen people" of an event's collection - by the row, never by the player's id: a private person
 * is listed without one (docs/features/collections/event-collections.md). What they added stays.
 */
readonly final class RemoveEventCollectionPerson
{
    public function __construct(
        public string $playerId,
        public string $personId,
    ) {
    }
}
