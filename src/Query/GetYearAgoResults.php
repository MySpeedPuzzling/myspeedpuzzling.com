<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\ToldYearAgo;
use SpeedPuzzling\Web\Services\YearAgoRules;

/**
 * The result a line "A year ago today" of the bell is about, as it is now (docs/features/quiet-notices.md)
 */
readonly final class GetYearAgoResults
{
    private const string READER = 'CAST(:playerId AS UUID)';

    public function __construct(
        private Connection $database,
        private YearAgoRules $yearAgoRules,
    ) {
    }

    /**
     * WHERE fragment about a row of `notification` of the player bound as `:playerId`: its result is still a nice memory of theirs.
     * The bell lists and counts by it (GetNotifications).
     */
    public function sqlIsThere(): string
    {
        return <<<SQL
EXISTS (
    SELECT 1
    FROM puzzle_solving_time year_ago
    INNER JOIN puzzle year_ago_puzzle ON year_ago_puzzle.id = year_ago.puzzle_id
    WHERE year_ago.id = notification.target_solving_time_id AND {$this->sqlIsTheirs()}
)
SQL;
    }

    public function ofNotification(string $notificationId, string $playerId): null|ToldYearAgo
    {
        /** @var false|array{id: string, name: string, finished_at: string} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
-- The day alone: with a late hour the reader's page would show the next one
SELECT year_ago.id, year_ago_puzzle.name, year_ago.finished_at::date AS finished_at
FROM notification
INNER JOIN puzzle_solving_time year_ago ON year_ago.id = notification.target_solving_time_id
INNER JOIN puzzle year_ago_puzzle ON year_ago_puzzle.id = year_ago.puzzle_id
WHERE notification.id = :notificationId AND notification.player_id = :playerId AND {$this->sqlIsTheirs()}
SQL,
            ['notificationId' => $notificationId, 'playerId' => $playerId],
        );

        return $row === false ? null : new ToldYearAgo($row['id'], $row['name'], new DateTimeImmutable($row['finished_at']));
    }

    /**
     * Is there anything to remind them of at all? Asked by the page that offers it
     */
    public function hasAnyBefore(string $playerId, DateTimeImmutable $day): bool
    {
        return $this->database->fetchOne(
            <<<SQL
SELECT EXISTS (
    SELECT 1
    FROM puzzle_solving_time year_ago
    INNER JOIN puzzle year_ago_puzzle ON year_ago_puzzle.id = year_ago.puzzle_id
    WHERE year_ago.finished_at < CAST(:day AS DATE) AND {$this->sqlIsTheirs()}
)
SQL,
            ['playerId' => $playerId, 'day' => $day->format('Y-m-d')],
        ) === true;
    }

    private function sqlIsTheirs(): string
    {
        return $this->yearAgoRules->sqlIsOf('year_ago', self::READER) . ' AND ' . $this->yearAgoRules->sqlIsNiceFor('year_ago', 'year_ago_puzzle', self::READER);
    }
}
