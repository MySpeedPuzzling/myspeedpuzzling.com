<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Creates an unpublished league under one home - a series or an organization (docs/features/leagues/README.md "Write model"). The slug is generated from the name unless one is given. `actingPlayerId` null = the internal API (authorised by its token); otherwise the player must be able to edit the home (or be an admin).
 */
readonly final class CreateLeague implements SerializedByLock
{
    public function __construct(
        public UuidInterface $leagueId,
        public string $name,
        public RoundCategory $category,
        public null|string $seriesId,
        public null|string $organizationId,
        public null|string $actingPlayerId,
        public null|string $slug = null,
        public null|string $description = null,
        public null|LeagueRules $rules = null,
        // Set = a ranking over time instead of a season (`category` and `rules` say nothing then)
        public null|RankingRules $rankingRules = null,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId->toString());
    }
}
