<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StageLock;

/**
 * The rows of slides whose pictures AddOnlineSlides stored - at the end of the deck, at most
 * RecordOnlineSlidesHandler::MAX_SLIDES per event (StageRefusal::TooManySlides refuses all). Under the event's StageLock.
 */
readonly final class RecordOnlineSlides implements SerializedByLock
{
    /**
     * @param list<array{id: string, path: string, bytes: int, width: int, height: int}> $slides
     */
    public function __construct(
        public string $competitionId,
        public string $playerId,
        public array $slides,
    ) {
    }

    public function lockKey(): string
    {
        return StageLock::key($this->competitionId);
    }
}
