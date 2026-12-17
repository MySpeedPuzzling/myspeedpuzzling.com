<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\EventCollectionAdders;
use SpeedPuzzling\Web\Value\EventCollectionHome;
use SpeedPuzzling\Web\Value\EventCollectionViewers;

/**
 * The organiser's switch of an event's or a series' collection (docs/features/collections/event-collections.md): on with
 * both answers, or off (the entries stay). The first time creates it - one per event or series, hence the lock.
 */
readonly final class SaveEventCollection implements SerializedByLock
{
    public function __construct(
        public string $playerId,
        public EventCollectionHome $home,
        public bool $enabled,
        public null|EventCollectionAdders $whoCanAdd,
        public null|EventCollectionViewers $whoCanSee,
    ) {
    }

    public function lockKey(): string
    {
        return 'event-collection-' . $this->home->key();
    }
}
