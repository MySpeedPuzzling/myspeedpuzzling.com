<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;

/**
 * Fixture players are all registered "now" (a brand-new account - since 2026-12-02 old enough for the free trial,
 * FreeTrial::MINIMUM_ACCOUNT_AGE_DAYS = 0). This puts a player where a test needs them.
 */
trait FreeTrialConditions
{
    private function registeredDaysAgo(Connection $database, string $playerId, int $days, int $hours = 0): void
    {
        $database->executeStatement(
            'UPDATE player SET registered_at = ' . TestClock::SQL_NOW . ' - make_interval(days => :days, hours => :hours) WHERE id = :id',
            ['days' => $days, 'hours' => $hours, 'id' => $playerId],
        );
    }
}
