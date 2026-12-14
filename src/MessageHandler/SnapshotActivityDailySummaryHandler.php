<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\SnapshotActivityDailySummary;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Rolls one UTC day of player_activity_day into per-locale aggregate rows,
 * with the active players per platform (web / iOS app / Android app - a player
 * seen on several counts in each, active_players stays the distinct total).
 * Idempotent: the day's summary rows are replaced wholesale, so re-runs and
 * backfills are safe. The "active membership" condition mirrors
 * GetPlayerProfile / PlayerProfile::fromDatabaseRow.
 */
#[AsMessageHandler]
readonly final class SnapshotActivityDailySummaryHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return int number of summary rows written
     */
    public function __invoke(SnapshotActivityDailySummary $message): int
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

        $day = $message->day ?? $now->modify('-1 day')->format('Y-m-d');
        $dayStart = new DateTimeImmutable($day . ' 00:00:00', new DateTimeZone('UTC'));
        $dayEnd = $dayStart->modify('+1 day');

        $connection = $this->entityManager->getConnection();

        /** @var array<array{locale: string, active_players: int|string, active_members: int|string, active_trials: int|string, active_web: int|string, active_ios: int|string, active_android: int|string, active_web_ios: int|string, active_web_android: int|string, active_web_computer: int|string}> $activityRows */
        $activityRows = $connection->executeQuery(
            <<<SQL
SELECT
    COALESCE(p.locale, 'unknown') AS locale,
    COUNT(*) AS active_players,
    COUNT(*) FILTER (WHERE
        (
            (m.ends_at IS NULL AND m.billing_period_ends_at IS NOT NULL)
            OR GREATEST(
                COALESCE(m.ends_at, m.billing_period_ends_at, '1970-01-01'::timestamp),
                COALESCE(m.granted_until, '1970-01-01'::timestamp)
            ) > :now
        )
        AND NOT (m.trial_ends_at IS NOT NULL AND m.trial_ends_at > :now AND m.billing_period_ends_at IS NULL)
    ) AS active_members,
    COUNT(*) FILTER (WHERE
        m.trial_ends_at IS NOT NULL AND m.trial_ends_at > :now AND m.billing_period_ends_at IS NULL
    ) AS active_trials,
    COUNT(*) FILTER (WHERE a.seen_web) AS active_web,
    COUNT(*) FILTER (WHERE a.seen_ios) AS active_ios,
    COUNT(*) FILTER (WHERE a.seen_android) AS active_android,
    COUNT(*) FILTER (WHERE a.seen_web_ios) AS active_web_ios,
    COUNT(*) FILTER (WHERE a.seen_web_android) AS active_web_android,
    COUNT(*) FILTER (WHERE a.seen_web_computer) AS active_web_computer
FROM player_activity_day a
JOIN player p ON p.id = a.player_id
LEFT JOIN membership m ON m.player_id = p.id
WHERE a.day = :day
GROUP BY 1
SQL,
            ['day' => $day, 'now' => $now->format('Y-m-d H:i:sP')],
        )->fetchAllAssociative();

        /** @var array<array{locale: string, new_registrations: int|string}> $registrationRows */
        $registrationRows = $connection->executeQuery(
            <<<SQL
SELECT COALESCE(p.locale, 'unknown') AS locale, COUNT(*) AS new_registrations
FROM player p
WHERE p.registered_at >= :dayStart AND p.registered_at < :dayEnd
GROUP BY 1
SQL,
            [
                'dayStart' => $dayStart->format('Y-m-d H:i:sP'),
                'dayEnd' => $dayEnd->format('Y-m-d H:i:sP'),
            ],
        )->fetchAllAssociative();

        /** @var array<string, array{active_players: int, active_members: int, active_trials: int, active_web: int, active_ios: int, active_android: int, active_web_ios: int, active_web_android: int, active_web_computer: int, new_registrations: int}> $byLocale */
        $byLocale = [];

        foreach ($activityRows as $row) {
            $byLocale[$row['locale']] = [
                'active_players' => (int) $row['active_players'],
                'active_members' => (int) $row['active_members'],
                'active_trials' => (int) $row['active_trials'],
                'active_web' => (int) $row['active_web'],
                'active_ios' => (int) $row['active_ios'],
                'active_android' => (int) $row['active_android'],
                'active_web_ios' => (int) $row['active_web_ios'],
                'active_web_android' => (int) $row['active_web_android'],
                'active_web_computer' => (int) $row['active_web_computer'],
                'new_registrations' => 0,
            ];
        }

        foreach ($registrationRows as $row) {
            $byLocale[$row['locale']] ??= [
                'active_players' => 0,
                'active_members' => 0,
                'active_trials' => 0,
                'active_web' => 0,
                'active_ios' => 0,
                'active_android' => 0,
                'active_web_ios' => 0,
                'active_web_android' => 0,
                'active_web_computer' => 0,
                'new_registrations' => 0,
            ];
            $byLocale[$row['locale']]['new_registrations'] = (int) $row['new_registrations'];
        }

        // Replace the day wholesale - stale locales from a previous run must not linger
        $connection->executeStatement(
            'DELETE FROM activity_daily_summary WHERE day = :day',
            ['day' => $day],
        );

        foreach ($byLocale as $locale => $counts) {
            $connection->executeStatement(
                'INSERT INTO activity_daily_summary (id, day, locale, active_players, active_members, active_trials, active_web, active_ios, active_android, active_web_ios, active_web_android, active_web_computer, new_registrations, computed_at)
                 VALUES (:id, :day, :locale, :activePlayers, :activeMembers, :activeTrials, :activeWeb, :activeIos, :activeAndroid, :activeWebIos, :activeWebAndroid, :activeWebComputer, :newRegistrations, :computedAt)',
                [
                    'id' => Uuid::uuid7()->toString(),
                    'day' => $day,
                    'locale' => $locale,
                    'activePlayers' => $counts['active_players'],
                    'activeMembers' => $counts['active_members'],
                    'activeTrials' => $counts['active_trials'],
                    'activeWeb' => $counts['active_web'],
                    'activeIos' => $counts['active_ios'],
                    'activeAndroid' => $counts['active_android'],
                    'activeWebIos' => $counts['active_web_ios'],
                    'activeWebAndroid' => $counts['active_web_android'],
                    'activeWebComputer' => $counts['active_web_computer'],
                    'newRegistrations' => $counts['new_registrations'],
                    'computedAt' => $now->format('Y-m-d H:i:sP'),
                ],
            );
        }

        return count($byLocale);
    }
}
