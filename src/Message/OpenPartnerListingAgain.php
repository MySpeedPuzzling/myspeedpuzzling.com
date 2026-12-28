<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * Undo after the owner closed their listing in the partner finder (docs/features/undo.md). Takes turns with "List me".
 */
readonly final class OpenPartnerListingAgain implements SerializedByLock
{
    public function __construct(
        public string $listingId,
        public string $competitionId,
        public string $playerId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
