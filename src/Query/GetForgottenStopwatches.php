<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\NotifiedStopwatch;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;

/**
 * Stopwatches that have been running for twelve hours without a pause (docs/features/stopwatch.md "Still running"). A
 * window: one left running for weeks before this was built, or while the job stood still, is never told.
 */
readonly final class GetForgottenStopwatches
{
    public const int HOURS_AT_LEAST = 12;
    public const int HOURS_AT_MOST = 30;

    /** Nobody is woken up: by the player's own clock */
    public const int HOUR_FROM = 8;
    public const int HOUR_UNTIL = 22;

    /** The same time of day as they started it - when we do not know their clock */
    public const int HOURS_WITHOUT_A_ZONE = 24;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<string> their ids
     */
    public function toRemindOf(DateTimeImmutable $now): array
    {
        $now = $now->setTimezone(new DateTimeZone('UTC'));

        /** @var list<array{id: string, started_at: string, timezone: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT running.id, running.started_at, running.timezone
FROM (
    SELECT stopwatch.id, player.timezone, stopwatch.laps->-1->>'start' AS started_at
    FROM stopwatch
    INNER JOIN player ON player.id = stopwatch.player_id
    WHERE stopwatch.status = :running
) running
-- As text with milliseconds, as the laps are stored, which sorts like the time: one odd row must not stop the job for everybody
WHERE running.started_at BETWEEN :from AND :to
    -- Told of exactly this: any other news about the stopwatch does not count
    AND NOT EXISTS (SELECT 1 FROM notification told WHERE told.target_stopwatch_id = running.id AND told.type = :told)
ORDER BY running.started_at, running.id
SQL,
            [
                'running' => StopwatchStatus::Running->value,
                'told' => NotificationType::StopwatchStillRunning->value,
                'from' => $now->modify('-' . self::HOURS_AT_MOST . ' hours')->format('Y-m-d H:i:s.v'),
                'to' => $now->modify('-' . self::HOURS_AT_LEAST . ' hours')->format('Y-m-d H:i:s.v'),
            ],
        );

        $ids = [];

        foreach ($rows as $row) {
            $startedAt = date_create_immutable($row['started_at'], new DateTimeZone('UTC'));
            $timezone = TimezoneIdentifier::known($row['timezone']);

            if ($startedAt === false) {
                continue;
            }

            if ($timezone === null) {
                $goodMoment = $startedAt <= $now->modify('-' . self::HOURS_WITHOUT_A_ZONE . ' hours');
            } else {
                $hour = (int) $now->setTimezone(new DateTimeZone($timezone))->format('G');
                $goodMoment = $hour >= self::HOUR_FROM && $hour < self::HOUR_UNTIL;
            }

            if ($goodMoment) {
                $ids[] = $row['id'];
            }
        }

        return $ids;
    }

    public function ofNotification(string $notificationId): null|NotifiedStopwatch
    {
        /** @var false|array{id: string, name: null|string} $row */
        $row = $this->database->fetchAssociative(
            'SELECT stopwatch.id, stopwatch.name FROM notification INNER JOIN stopwatch ON stopwatch.id = notification.target_stopwatch_id WHERE notification.id = :id',
            ['id' => $notificationId],
        );

        return $row === false ? null : new NotifiedStopwatch($row['id'], $row['name']);
    }
}
