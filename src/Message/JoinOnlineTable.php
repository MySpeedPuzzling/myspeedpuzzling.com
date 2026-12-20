<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * "Join" a table of the lounge (venue-parts.md §4 "Tables", "As built: F3"): the person sits down when there is a seat
 * (at most 8), or knocks at a "Knock first" table - the people sitting there answer (AnswerTableKnock) within 60 s.
 * Sitting at one table leaves any other. The handler answers `sitting` or `knocking`; under the lounge's lock.
 */
readonly final class JoinOnlineTable implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $roundId,
        public string $participantId,
        public string $tableId,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
