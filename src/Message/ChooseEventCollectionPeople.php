<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * Adds people to the "Chosen people" of an event's collection (docs/features/collections/event-collections.md)
 */
readonly final class ChooseEventCollectionPeople implements SerializedByLock
{
    /**
     * @param list<string> $chosenPlayerIds
     */
    public function __construct(
        public string $playerId,
        public string $collectionId,
        public array $chosenPlayerIds,
    ) {
    }

    public function lockKey(): string
    {
        return 'event-collection-people-' . strtolower($this->collectionId);
    }
}
