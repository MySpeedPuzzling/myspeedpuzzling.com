<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StageLock;

/**
 * A host sorts the event's slides and marks them (venue-parts.md §3): `order` = slide ids, first first (a slide left out
 * keeps its place after them), `heldBack` = the slides marked "Not before the start". Under the event's StageLock.
 */
readonly final class ArrangeOnlineSlides implements SerializedByLock
{
    /**
     * @param list<string> $order
     * @param list<string> $heldBack
     */
    public function __construct(
        public string $competitionId,
        public string $playerId,
        public array $order,
        public array $heldBack,
    ) {
    }

    public function lockKey(): string
    {
        return StageLock::key($this->competitionId);
    }
}
