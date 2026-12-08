<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The event's team arranges its Official photos (docs/features/galleries.md §4.2): `$order` lists photos of one page of
 * the tab in their new order - they swap among the places they held, every other photo keeps its own, and the whole tab
 * is numbered 1..n again. Ids that are not the event's official photos are ignored.
 */
readonly final class ReorderOfficialEventPhotos implements SerializedByLock
{
    /**
     * @param list<string> $order
     */
    public function __construct(
        public string $competitionId,
        public string $playerId,
        public array $order,
    ) {
    }

    public function lockKey(): string
    {
        return HideResultFromEventPhotos::lockKeyOf($this->competitionId);
    }
}
