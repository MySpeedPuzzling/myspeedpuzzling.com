<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * "Draw another one instead" (docs/features/online-competitions/venue-parts.md §6 "Steps" 3 - not here, already won):
 * the winner is marked replaced and stays in the history, one new winner is drawn in the same way and takes their turn.
 * The handler answers the new winner's id.
 */
readonly final class ReplaceGiveawayWinner implements SerializedByLock
{
    public function __construct(
        public string $winnerId,
        public string $competitionId,
        public string $hostPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
