<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;
use SpeedPuzzling\Web\Value\League\Ranking\RankingPairAnswer;

/**
 * An event that a ranking has from two sources: is it one, and whose points count? (LeagueRankingEventPair)
 */
readonly final class AnswerRankingEventPair implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public string $pairId,
        public RankingPairAnswer $answer,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
