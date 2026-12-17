<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "I bring these" (docs/features/collections/event-collections.md): one puzzle found or scanned, or the ones ticked in an
 * own collection. Answers with a SelectedPuzzlesOutcome. One at a time per person and collection: the cap and "already
 * there" are read before the rows are written.
 */
readonly final class AddPuzzlesToEventCollection implements SerializedByLock
{
    /**
     * @param list<string> $puzzleIds
     */
    public function __construct(
        public string $playerId,
        public string $collectionId,
        public array $puzzleIds,
    ) {
    }

    public function lockKey(): string
    {
        return 'event-collection-entries-' . strtolower($this->collectionId) . '-' . strtolower($this->playerId);
    }
}
