<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * The results of a round changed: its lines in one ranking are counted again (RankingRounds), or go with the results.
 * Asynchronous - sent after the results were committed (RankingsFollowingResults, OfficialRoundResultsPublished).
 */
readonly final class RecalculateRankingRound implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public string $roundId,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
