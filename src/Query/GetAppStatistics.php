<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\AppMembershipStarts;
use SpeedPuzzling\Web\Results\AppRetention;
use SpeedPuzzling\Web\Results\AppSwitchComparison;
use SpeedPuzzling\Web\Value\AppMetric;
use SpeedPuzzling\Web\Value\Platform;

/**
 * The numbers of /admin/apps (docs/features/activity-analytics.md "The page"): who uses the apps and the web, where
 * people sign up, add results and pay. Aggregates only, no player ever leaves this class.
 *
 * `$from` and `$to` are UTC days, both included. The stores' review accounts are never counted; the testers are left out
 * by the page asking from the launch day on (AppLaunch).
 */
readonly final class GetAppStatistics
{
    /** Days before and after the first day in an app that switchComparison() compares */
    public const int COMPARED_DAYS = 28;

    /** A paid day more than this many days after the last one = the membership ended in between */
    private const int MEMBERSHIP_GAP_DAYS = 7;

    // The store review accounts (docs/features/mobile-apps/releasing.md) - signed in by robots and reviewers
    private const string REAL_PLAYER = "NOT EXISTS (
        SELECT 1 FROM user_account
        WHERE user_account.user_id = player.user_id AND (user_account.email LIKE 'app-review%@myspeedpuzzling.com' OR user_account.email = 'play-review@myspeedpuzzling.com')
    )";

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Players by the day they were first seen signed in to an app - in their first app only, so somebody with an iPhone
     * and an Android tablet is one player.
     *
     * @return list<array{day: string, platform: string, type: string, players: int}> type = AppUserType or `unknown`
     */
    public function newAppPlayers(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $real = self::REAL_PLAYER;

        /** @var list<array{day: string, platform: string, type: string, players: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH first_app AS (
    SELECT DISTINCT ON (player_app.player_id)
        (player_app.first_seen_at AT TIME ZONE 'UTC')::date AS day, player_app.platform, player_app.started_as
    FROM player_app
    JOIN player ON player.id = player_app.player_id
    WHERE {$real}
    ORDER BY player_app.player_id, player_app.first_seen_at
)
SELECT day::text AS day, platform, COALESCE(started_as, 'unknown') AS type, COUNT(*) AS players
FROM first_app
WHERE day BETWEEN :from AND :to
GROUP BY 1, 2, 3
ORDER BY 1, 2, 3
SQL,
            self::period($from, $to),
        );

        return array_map(static fn (array $row): array => [...$row, 'players' => (int) $row['players']], $rows);
    }

    /**
     * `unknown` = on the web, on a device nobody noted: every account without one is from before the apps were public
     * (the last one from 2026-12-02), and each sign-up since 2026-12-13 notes its device.
     *
     * @return list<array{day: string, device: string, players: int}> device = ClientDevice or `unknown`
     */
    public function signUps(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $real = self::REAL_PLAYER;

        /** @var list<array{day: string, device: string, players: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT player.registered_at::date::text AS day, COALESCE(player.registered_from, 'unknown') AS device, COUNT(*) AS players
FROM player
WHERE player.registered_at >= CAST(:from AS date) AND player.registered_at < CAST(:to AS date) + 1
    AND player.user_id IS NOT NULL
    AND {$real}
GROUP BY 1, 2
ORDER BY 1, 2
SQL,
            self::period($from, $to),
        );

        return array_map(static fn (array $row): array => [...$row, 'players' => (int) $row['players']], $rows);
    }

    /**
     * Active players of each day - somebody on two devices counts in each.
     *
     * @return list<array{day: string, ios_app: int, android_app: int, web_phone: int, web_computer: int, web: int}>
     */
    public function activeByDay(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $real = self::REAL_PLAYER;

        /** @var list<array{day: string, ios_app: int|string, android_app: int|string, web_phone: int|string, web_computer: int|string, web: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    activity.day::text AS day,
    COUNT(*) FILTER (WHERE activity.seen_ios) AS ios_app,
    COUNT(*) FILTER (WHERE activity.seen_android) AS android_app,
    COUNT(*) FILTER (WHERE activity.seen_web_ios OR activity.seen_web_android) AS web_phone,
    COUNT(*) FILTER (WHERE activity.seen_web_computer) AS web_computer,
    COUNT(*) FILTER (WHERE activity.seen_web) AS web
FROM player_activity_day activity
JOIN player ON player.id = activity.player_id
WHERE activity.day BETWEEN :from AND :to AND {$real}
GROUP BY activity.day
ORDER BY activity.day
SQL,
            self::period($from, $to),
        );

        return array_map(static fn (array $row): array => [
            'day' => $row['day'],
            'ios_app' => (int) $row['ios_app'],
            'android_app' => (int) $row['android_app'],
            'web_phone' => (int) $row['web_phone'],
            'web_computer' => (int) $row['web_computer'],
            'web' => (int) $row['web'],
        ], $rows);
    }

    /**
     * Distinct players seen signed in to the app on at least one day of the period.
     */
    public function appUsers(Platform $app, DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        $real = self::REAL_PLAYER;
        $seen = match ($app) {
            Platform::Ios => 'activity.seen_ios',
            Platform::Android => 'activity.seen_android',
            Platform::Web => 'activity.seen_web',
        };

        $players = $this->database->fetchOne(
            <<<SQL
SELECT COUNT(DISTINCT activity.player_id)
FROM player_activity_day activity
JOIN player ON player.id = activity.player_id
WHERE activity.day BETWEEN :from AND :to AND {$seen} AND {$real}
SQL,
            self::period($from, $to),
        );

        return self::int($players);
    }

    /**
     * Distinct players of the whole period by what they used: only the web, only an app, or both - and how many of them
     * paid on one of the days they were active (membership_day, known since 2026-12-11).
     *
     * @return array<'web'|'app'|'both', array{players: int, paid: int}>
     */
    public function activeByUse(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $real = self::REAL_PLAYER;

        /** @var list<array{use: 'web'|'app'|'both', players: int|string, paid: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH players AS (
    SELECT
        activity.player_id,
        BOOL_OR(activity.seen_web) AS web,
        BOOL_OR(activity.seen_ios OR activity.seen_android) AS app,
        BOOL_OR(COALESCE(membership_day.paid, false)) AS paid
    FROM player_activity_day activity
    JOIN player ON player.id = activity.player_id
    LEFT JOIN membership_day ON membership_day.player_id = activity.player_id AND membership_day.day = activity.day
    WHERE activity.day BETWEEN :from AND :to AND {$real}
    GROUP BY activity.player_id
)
SELECT CASE WHEN web AND app THEN 'both' WHEN app THEN 'app' ELSE 'web' END AS use, COUNT(*) AS players, COUNT(*) FILTER (WHERE paid) AS paid
FROM players
GROUP BY 1
SQL,
            self::period($from, $to),
        );

        $result = ['web' => ['players' => 0, 'paid' => 0], 'app' => ['players' => 0, 'paid' => 0], 'both' => ['players' => 0, 'paid' => 0]];

        foreach ($rows as $row) {
            $result[$row['use']] = ['players' => (int) $row['players'], 'paid' => (int) $row['paid']];
        }

        return $result;
    }

    /**
     * Who still comes back: of the players whose first day in an app was at least N days ago, how many were in that app
     * N days later or any time after. One row per app and user type.
     *
     * @return list<AppRetention>
     */
    public function retention(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $real = self::REAL_PLAYER;
        $columns = [];

        foreach (AppRetention::DAYS as $days) {
            $columns[] = "COUNT(*) FILTER (WHERE first_day + {$days} <= CAST(:to AS date)) AS old_enough_{$days}";
            $columns[] = "COUNT(*) FILTER (WHERE first_day + {$days} <= CAST(:to AS date) AND last_day >= first_day + {$days}) AS kept_{$days}";
        }

        $columns = implode(",\n    ", $columns);

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH apps AS (
    SELECT
        player_app.platform,
        COALESCE(player_app.started_as, 'unknown') AS type,
        (player_app.first_seen_at AT TIME ZONE 'UTC')::date AS first_day,
        (player_app.last_seen_at AT TIME ZONE 'UTC')::date AS last_day
    FROM player_app
    JOIN player ON player.id = player_app.player_id
    WHERE {$real}
)
SELECT platform, type, COUNT(*) AS players,
    {$columns}
FROM apps
WHERE first_day BETWEEN :from AND :to
GROUP BY platform, type
ORDER BY platform DESC, players DESC
SQL,
            self::period($from, $to),
        );

        $retention = [];

        foreach ($rows as $row) {
            $kept = [];

            foreach (AppRetention::DAYS as $days) {
                $kept[$days] = ['of' => self::int($row['old_enough_' . $days]), 'kept' => self::int($row['kept_' . $days])];
            }

            $retention[] = new AppRetention(
                platform: is_string($row['platform']) ? $row['platform'] : '',
                type: is_string($row['type']) ? $row['type'] : '',
                players: self::int($row['players']),
                kept: $kept,
            );
        }

        return $retention;
    }

    /**
     * The same players before and after their first day in an app - everybody who had an account at least
     * COMPARED_DAYS before it and whose COMPARED_DAYS after it have passed. Comparing app players with web players would
     * only say that keen players take the app.
     */
    public function switchComparison(DateTimeImmutable $from, DateTimeImmutable $to): AppSwitchComparison
    {
        $real = self::REAL_PLAYER;
        $days = self::COMPARED_DAYS;
        // An imported result carries the day it was solved, not the day it was added - old ones would count as "before"
        $addedByHand = "(result.created_via IS NULL OR result.created_via NOT IN ('event_import', 'spreadsheet_import', 'bulk'))";

        $row = $this->database->fetchAssociative(
            <<<SQL
WITH switched AS (
    SELECT player_app.player_id, MIN((player_app.first_seen_at AT TIME ZONE 'UTC')::date) AS day
    FROM player_app
    JOIN player ON player.id = player_app.player_id
    WHERE {$real}
    GROUP BY player_app.player_id, player.registered_at
    HAVING MIN((player_app.first_seen_at AT TIME ZONE 'UTC')::date) BETWEEN :from AND :to
        AND MIN((player_app.first_seen_at AT TIME ZONE 'UTC')::date) + {$days} <= CAST(:to AS date)
        AND player.registered_at < MIN((player_app.first_seen_at AT TIME ZONE 'UTC')::date) - {$days}
), compared AS (
    SELECT
        (SELECT COUNT(*) FROM player_activity_day activity WHERE activity.player_id = switched.player_id AND activity.day >= switched.day - {$days} AND activity.day < switched.day) AS days_before,
        (SELECT COUNT(*) FROM player_activity_day activity WHERE activity.player_id = switched.player_id AND activity.day >= switched.day AND activity.day < switched.day + {$days}) AS days_after,
        (SELECT COUNT(*) FROM puzzle_solving_time result WHERE result.player_id = switched.player_id AND {$addedByHand} AND result.tracked_at >= switched.day - {$days} AND result.tracked_at < switched.day) AS results_before,
        (SELECT COUNT(*) FROM puzzle_solving_time result WHERE result.player_id = switched.player_id AND {$addedByHand} AND result.tracked_at >= switched.day AND result.tracked_at < switched.day + {$days}) AS results_after
    FROM switched
)
SELECT COUNT(*) AS players, AVG(days_before) AS days_before, AVG(days_after) AS days_after, AVG(results_before) AS results_before, AVG(results_after) AS results_after
FROM compared
SQL,
            self::period($from, $to),
        );

        $average = static fn (string $column): float => is_array($row) && is_numeric($row[$column] ?? null) ? round((float) $row[$column], 1) : 0.0;

        return new AppSwitchComparison(
            players: is_array($row) ? self::int($row['players']) : 0,
            activeDaysBefore: $average('days_before'),
            activeDaysAfter: $average('days_after'),
            resultsBefore: $average('results_before'),
            resultsAfter: $average('results_after'),
        );
    }

    /**
     * Results added through the form, and by how many players. The API and imports are not counted (ResultEntry).
     *
     * @return list<array{device: string, results: int, players: int}>
     */
    public function resultsByDevice(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $real = self::REAL_PLAYER;

        /** @var list<array{device: string, results: int|string, players: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT result_entry.device, COUNT(*) AS results, COUNT(DISTINCT result_entry.player_id) AS players
FROM result_entry
JOIN player ON player.id = result_entry.player_id
WHERE result_entry.added_at >= CAST(:from AS date) AND result_entry.added_at < CAST(:to AS date) + 1 AND {$real}
GROUP BY 1
ORDER BY results DESC
SQL,
            self::period($from, $to),
        );

        return array_map(static fn (array $row): array => ['device' => $row['device'], 'results' => (int) $row['results'], 'players' => (int) $row['players']], $rows);
    }

    /**
     * Paid memberships that began in the period, by who bills them (`unknown` = not recorded or a store's test purchase),
     * and how many of those players already had an app, or had come to it from the web, when they began to pay.
     *
     * Read from membership_day: the first day of a run of paid days; the first recorded day of all is no beginning.
     *
     * @return list<AppMembershipStarts>
     */
    public function membershipStarts(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $real = self::REAL_PLAYER;
        $gap = self::MEMBERSHIP_GAP_DAYS;

        /** @var list<array{billed_by: string, started: int|string, had_app: int|string, moved_from_web: int|string, changed_biller: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH paid_days AS (
    SELECT
        membership_day.player_id, membership_day.day, membership_day.billed_by,
        LAG(membership_day.day) OVER player_days AS previous_day,
        LAG(membership_day.billed_by) OVER player_days AS previous_billed_by
    FROM membership_day
    WHERE membership_day.paid AND membership_day.day BETWEEN CAST(:from AS date) - ({$gap} + 1) AND CAST(:to AS date)
    WINDOW player_days AS (PARTITION BY membership_day.player_id ORDER BY membership_day.day)
), changes AS (
    SELECT paid_days.*, previous_day IS NULL OR day - previous_day > {$gap} AS started
    FROM paid_days
    WHERE day >= :from AND day > (SELECT MIN(day) FROM membership_day)
)
SELECT
    COALESCE(changes.billed_by, 'unknown') AS billed_by,
    COUNT(*) FILTER (WHERE started) AS started,
    COUNT(*) FILTER (WHERE started AND app.first_day <= changes.day) AS had_app,
    COUNT(*) FILTER (WHERE started AND app.first_day <= changes.day AND app.moved_from_web) AS moved_from_web,
    COUNT(*) FILTER (WHERE NOT started) AS changed_biller
FROM changes
JOIN player ON player.id = changes.player_id
LEFT JOIN (
    SELECT player_id, MIN((first_seen_at AT TIME ZONE 'UTC')::date) AS first_day, BOOL_AND(started_as IS DISTINCT FROM 'new') AS moved_from_web
    FROM player_app
    GROUP BY player_id
) app ON app.player_id = changes.player_id
WHERE {$real} AND (started OR changes.billed_by <> changes.previous_billed_by)
GROUP BY 1
ORDER BY started DESC
SQL,
            self::period($from, $to),
        );

        return array_map(static fn (array $row): AppMembershipStarts => new AppMembershipStarts(
            billedBy: $row['billed_by'],
            started: (int) $row['started'],
            hadApp: (int) $row['had_app'],
            movedFromWeb: (int) $row['moved_from_web'],
            changedBiller: (int) $row['changed_biller'],
        ), $rows);
    }

    /**
     * Paid memberships whose last paid day is in the period, by who billed them. Known only MEMBERSHIP_GAP_DAYS after the
     * last day, so the newest ends are still missing.
     *
     * @return array<string, int> BillingSource or `unknown` => players
     */
    public function membershipEnds(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $real = self::REAL_PLAYER;
        $gap = self::MEMBERSHIP_GAP_DAYS;

        /** @var array<string, int|string> $rows */
        $rows = $this->database->fetchAllKeyValue(
            <<<SQL
WITH paid_days AS (
    SELECT
        membership_day.player_id, membership_day.day, membership_day.billed_by,
        LEAD(membership_day.day) OVER (PARTITION BY membership_day.player_id ORDER BY membership_day.day) AS next_day
    FROM membership_day
    WHERE membership_day.paid AND membership_day.day >= :from
)
SELECT COALESCE(paid_days.billed_by, 'unknown'), COUNT(*)
FROM paid_days
JOIN player ON player.id = paid_days.player_id
WHERE paid_days.day <= :to
    AND paid_days.day + {$gap} < (SELECT MAX(day) FROM membership_day)
    AND (paid_days.next_day IS NULL OR paid_days.next_day - paid_days.day > {$gap})
    AND {$real}
GROUP BY 1
SQL,
            self::period($from, $to),
        );

        return array_map(intval(...), $rows);
    }

    /**
     * Push notifications: sent, opened, and the players with an app who can get them at all.
     *
     * @return array{sent: int, opened: int, players_with_app: int, players_with_push: int}
     */
    public function push(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $real = self::REAL_PLAYER;

        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT
    (SELECT COUNT(*) FROM sent_push WHERE sent_at >= CAST(:from AS date) AND sent_at < CAST(:to AS date) + 1) AS sent,
    (SELECT COUNT(opened_at) FROM sent_push WHERE sent_at >= CAST(:from AS date) AND sent_at < CAST(:to AS date) + 1) AS opened,
    COUNT(DISTINCT player_app.player_id) AS players_with_app,
    COUNT(DISTINCT push_device.player_id) AS players_with_push
FROM player_app
JOIN player ON player.id = player_app.player_id
LEFT JOIN push_device ON push_device.player_id = player_app.player_id
WHERE player_app.last_seen_at >= CAST(:from AS date) AND player_app.first_seen_at < CAST(:to AS date) + 1 AND {$real}
SQL,
            self::period($from, $to),
        );

        $row = is_array($row) ? $row : [];

        return [
            'sent' => self::int($row['sent'] ?? 0),
            'opened' => self::int($row['opened'] ?? 0),
            'players_with_app' => self::int($row['players_with_app'] ?? 0),
            'players_with_push' => self::int($row['players_with_push'] ?? 0),
        ];
    }

    /**
     * @return list<array{device: string, segment: string, value: int}> the biggest first
     */
    public function metric(AppMetric $metric, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        /** @var list<array{device: string, segment: string, value: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT device, segment, SUM(value) AS value
FROM app_metric_day
WHERE metric = :metric AND day BETWEEN :from AND :to
GROUP BY device, segment
ORDER BY value DESC, segment, device
SQL,
            ['metric' => $metric->value, ...self::period($from, $to)],
        );

        return array_map(static fn (array $row): array => [...$row, 'value' => (int) $row['value']], $rows);
    }

    /**
     * @return list<array{day: string, device: string, players: int}>
     */
    public function metricByDay(AppMetric $metric, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        /** @var list<array{day: string, device: string, players: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT day::text AS day, device, SUM(value) AS players
FROM app_metric_day
WHERE metric = :metric AND day BETWEEN :from AND :to
GROUP BY app_metric_day.day, device
ORDER BY app_metric_day.day, device
SQL,
            ['metric' => $metric->value, ...self::period($from, $to)],
        );

        return array_map(static fn (array $row): array => [...$row, 'players' => (int) $row['players']], $rows);
    }

    /**
     * The last day each store has reported so far (the stores are a few days late), whatever the period.
     *
     * @return array<string, DateTimeImmutable> device (ClientDevice of the app) => UTC day
     */
    public function lastStoreDays(): array
    {
        /** @var array<string, string> $rows */
        $rows = $this->database->fetchAllKeyValue(
            'SELECT device, MAX(day)::text FROM app_metric_day WHERE metric = :metric GROUP BY device',
            ['metric' => AppMetric::StoreInstalls->value],
        );

        $days = [];

        foreach ($rows as $device => $day) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('UTC'));

            if ($date !== false) {
                $days[$device] = $date;
            }
        }

        return $days;
    }

    /**
     * The average rating on Google Play as of the last day known.
     */
    public function storeRating(DateTimeImmutable $to): null|float
    {
        $value = $this->database->fetchOne(
            'SELECT value FROM app_metric_day WHERE metric = :metric AND day <= :to ORDER BY day DESC LIMIT 1',
            ['metric' => AppMetric::StoreRating->value, 'to' => $to->format('Y-m-d')],
        );

        return is_numeric($value) ? (int) $value / 100 : null;
    }

    /**
     * @return array{from: string, to: string}
     */
    private static function period(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
