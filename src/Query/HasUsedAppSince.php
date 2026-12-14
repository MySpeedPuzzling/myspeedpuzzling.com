<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\Platform;

/**
 * Whether a player's first day in one of our apps (player_app, docs/features/activity-analytics.md) was at that moment
 * or earlier. An app the player was never seen in - or opened for the first time just now, the row is written after the
 * answer - is a no.
 */
readonly final class HasUsedAppSince
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function check(string $playerId, Platform $platform, DateTimeImmutable $since): bool
    {
        return $this->database->executeQuery(<<<SQL
SELECT 1
FROM player_app
WHERE player_id = :playerId
    AND platform = :platform
    AND first_seen_at <= :since
SQL, [
            'playerId' => $playerId,
            'platform' => $platform->value,
            'since' => $since->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
        ])->fetchOne() !== false;
    }
}
