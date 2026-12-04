<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Name, address, description, category and rules of a league. The category is refused once the league has rounds (LeagueCategoryLocked); `slug` null = kept.
 */
readonly final class EditLeague implements SerializedByLock
{
    public function __construct(
        public string $leagueId,
        public string $name,
        public null|string $description,
        public RoundCategory $category,
        public LeagueRules $rules,
        public null|string $slug = null,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
