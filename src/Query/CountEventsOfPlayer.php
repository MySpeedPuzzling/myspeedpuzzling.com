<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * "3 events" on a player's profile (docs/features/player-profile.md): the public events held in one place that have ended and
 * where the player was on the list or has a result - what the achievement Competitor counts, so both say the same number. An
 * online event is not in it, nor a draft or an event that is not approved.
 */
readonly final class CountEventsOfPlayer
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function attended(string $playerId): int
    {
        $events = AchievementSqlRules::COMPETITOR_EVENTS;

        /** @var int $count */
        $count = $this->database->fetchOne("SELECT COUNT(*) FROM ({$events}) attended", [
            'playerId' => $playerId,
            'today' => $this->clock->now()->format('Y-m-d'),
        ]);

        return $count;
    }
}
