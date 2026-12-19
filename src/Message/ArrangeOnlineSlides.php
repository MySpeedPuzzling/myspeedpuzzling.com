<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StageLock;

/**
 * A host sorts the event's slides (venue-parts.md §3): `order` = slide ids, first first (a slide left out keeps its
 * place after them). Order only - "Not before the start" is HoldOnlineSlide, one slide at a time, so an order sent from
 * an older view never takes a mark another host just set. Under the event's StageLock.
 */
readonly final class ArrangeOnlineSlides implements SerializedByLock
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
        return StageLock::key($this->competitionId);
    }
}
