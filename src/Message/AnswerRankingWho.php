<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * "Who is who?" of a ranking: whose the waiting lines are - a person, or null = somebody else (a person of their own). The
 * answers are kept (LeagueRankingDecision).
 */
readonly final class AnswerRankingWho implements SerializedByLock
{
    /**
     * @param array<string, null|string> $answers line id => person id
     */
    public function __construct(
        public string $leagueId,
        public array $answers,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
