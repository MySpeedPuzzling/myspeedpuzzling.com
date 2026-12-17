<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;

/**
 * Name, address, description, rules and the rounds left out of a ranking over time (docs/features/leagues/ranking.md) -
 * a season is edited by EditLeague. `slug` null = kept. Other rules or rounds = its lines are counted again at once.
 */
readonly final class EditRanking implements SerializedByLock
{
    /**
     * @param list<string> $leftOutRoundIds the whole list
     */
    public function __construct(
        public string $leagueId,
        public string $name,
        public null|string $description,
        public RankingRules $rules,
        public array $leftOutRoundIds,
        public null|string $slug = null,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
