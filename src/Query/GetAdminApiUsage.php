<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\AdminApiUsageSummary;
use SpeedPuzzling\Web\Results\AdminApiUsageUserRow;
use SpeedPuzzling\Web\Results\ApiUsageOperationRow;
use SpeedPuzzling\Web\Value\ApiUsageWindow;

/**
 * The admin overview of the public API (/admin/api-usage, docs/features/api/usage-statistics.md):
 * who uses it, grouped the way people think of it - one row per app (its own client_credentials
 * calls + every player signed in through it) and one per personal access token.
 * Admin only: it names players and apps.
 */
readonly final class GetAdminApiUsage
{
    // An app's caller keys (client:… and oauth:…) share oauth2_client_identifier; a token's rows have its id
    private const string GROUP = "CASE WHEN %1\$s.personal_access_token_id IS NOT NULL THEN 'pat:' || %1\$s.personal_access_token_id::text ELSE 'app:' || %1\$s.oauth2_client_identifier END";

    public function __construct(
        private Connection $database,
    ) {
    }

    public function summary(ApiUsageWindow $window): AdminApiUsageSummary
    {
        $group = sprintf(self::GROUP, 'u');

        /** @var array{today: null|int|string, yesterday: null|int|string, requests: null|int|string, client_errors: null|int|string, rate_limited: null|int|string, server_errors: null|int|string, apps: int|string, tokens: int|string, players: int|string} $row */
        $row = $this->database->executeQuery(
            <<<SQL
SELECT
    SUM(u.requests) FILTER (WHERE u.day = :today) AS today,
    SUM(u.requests) FILTER (WHERE u.day = :yesterday) AS yesterday,
    SUM(u.requests) FILTER (WHERE u.day >= :from) AS requests,
    SUM(u.requests) FILTER (WHERE u.day >= :from AND u.status_class = '4xx') AS client_errors,
    SUM(u.requests) FILTER (WHERE u.day >= :from AND u.status_class = '429') AS rate_limited,
    SUM(u.requests) FILTER (WHERE u.day >= :from AND u.status_class = '5xx') AS server_errors,
    COUNT(DISTINCT {$group}) FILTER (WHERE u.day >= :from AND u.personal_access_token_id IS NULL) AS apps,
    COUNT(DISTINCT {$group}) FILTER (WHERE u.day >= :from AND u.personal_access_token_id IS NOT NULL) AS tokens,
    COUNT(DISTINCT u.player_id) FILTER (WHERE u.day >= :from AND u.caller_key LIKE 'oauth:%') AS players
FROM api_usage_day u
WHERE u.day >= :from AND u.day <= :today
SQL,
            self::parameters($window) + ['yesterday' => $window->today->modify('-1 day')->format('Y-m-d')],
        )->fetchAssociative(); // an aggregate without GROUP BY always returns one row

        /** @var null|string $lastRequestAt */
        $lastRequestAt = $this->database->executeQuery(
            'SELECT MAX(c.last_request_at) FROM api_caller_day c WHERE c.day >= :from AND c.day <= :today',
            self::parameters($window),
        )->fetchOne();

        return new AdminApiUsageSummary(
            requestsToday: (int) $row['today'],
            requestsYesterday: (int) $row['yesterday'],
            requests: (int) $row['requests'],
            clientErrors: (int) $row['client_errors'],
            rateLimited: (int) $row['rate_limited'],
            serverErrors: (int) $row['server_errors'],
            apps: (int) $row['apps'],
            tokens: (int) $row['tokens'],
            playersThroughApps: (int) $row['players'],
            lastRequestAt: $lastRequestAt !== null ? new DateTimeImmutable($lastRequestAt) : null,
        );
    }

    /**
     * @return list<AdminApiUsageUserRow> busiest first
     */
    public function users(ApiUsageWindow $window): array
    {
        $usageGroup = sprintf(self::GROUP, 'u');
        $callerGroup = sprintf(self::GROUP, 'c');

        /**
         * @var list<array{
         *     grp: string,
         *     client_id: null|string,
         *     requests: int|string,
         *     client_errors: null|int|string,
         *     rate_limited: null|int|string,
         *     server_errors: null|int|string,
         *     duration: int|string,
         *     players: int|string,
         *     peak: null|int|string,
         *     last_request_at: null|string,
         *     token_name: null|string,
         *     token_revoked: null|bool,
         *     client_name: null|string,
         *     request_id: null|string,
         *     owner_id: null|string,
         *     owner_name: null|string,
         *     owner_code: null|string,
         * }> $rows
         */
        $rows = $this->database->executeQuery(
            <<<SQL
WITH usage AS (
    SELECT
        {$usageGroup} AS grp,
        MIN(u.personal_access_token_id::text)::uuid AS token_id,
        MIN(u.oauth2_client_identifier) AS client_id,
        SUM(u.requests) AS requests,
        SUM(u.requests) FILTER (WHERE u.status_class = '4xx') AS client_errors,
        SUM(u.requests) FILTER (WHERE u.status_class = '429') AS rate_limited,
        SUM(u.requests) FILTER (WHERE u.status_class = '5xx') AS server_errors,
        SUM(u.duration_ms_total) AS duration,
        COUNT(DISTINCT u.player_id) FILTER (WHERE u.caller_key LIKE 'oauth:%') AS players
    FROM api_usage_day u
    WHERE u.day >= :from AND u.day <= :today
    GROUP BY 1
),
activity AS (
    SELECT {$callerGroup} AS grp, MAX(c.peak_requests_per_minute) AS peak, MAX(c.last_request_at) AS last_request_at
    FROM api_caller_day c
    WHERE c.day >= :from AND c.day <= :today
    GROUP BY 1
)
SELECT
    usage.grp,
    usage.client_id,
    usage.requests,
    usage.client_errors,
    usage.rate_limited,
    usage.server_errors,
    usage.duration,
    usage.players,
    activity.peak,
    activity.last_request_at,
    t.name AS token_name,
    t.revoked_at IS NOT NULL AS token_revoked,
    cl.name AS client_name,
    r.id AS request_id,
    owner.id AS owner_id,
    owner.name AS owner_name,
    owner.code AS owner_code
FROM usage
LEFT JOIN activity ON activity.grp = usage.grp
LEFT JOIN personal_access_token t ON t.id = usage.token_id
LEFT JOIN oauth2_client cl ON usage.token_id IS NULL AND cl.identifier = usage.client_id
LEFT JOIN LATERAL (
    -- One registration per app in practice; the approved, newest one should there ever be more
    SELECT ocr.id, ocr.player_id
    FROM oauth2_client_request ocr
    WHERE usage.token_id IS NULL AND ocr.client_identifier = usage.client_id
    ORDER BY ocr.status = 'approved' DESC, ocr.created_at DESC
    LIMIT 1
) r ON TRUE
LEFT JOIN player owner ON owner.id = COALESCE(t.player_id, r.player_id)
ORDER BY usage.requests DESC, usage.grp
SQL,
            self::parameters($window),
        )->fetchAllAssociative();

        return array_map(
            static function (array $row): AdminApiUsageUserRow {
                $isApp = str_starts_with($row['grp'], 'app:');

                return new AdminApiUsageUserRow(
                    key: $row['grp'],
                    isApp: $isApp,
                    name: $isApp ? $row['client_name'] : $row['token_name'],
                    clientIdentifier: $isApp ? $row['client_id'] : null,
                    clientRequestId: $row['request_id'],
                    tokenRevoked: $row['token_revoked'] === true,
                    ownerId: $row['owner_id'],
                    ownerName: $row['owner_name'],
                    ownerCode: $row['owner_code'],
                    players: (int) $row['players'],
                    requests: (int) $row['requests'],
                    clientErrors: (int) $row['client_errors'],
                    rateLimited: (int) $row['rate_limited'],
                    serverErrors: (int) $row['server_errors'],
                    durationMsTotal: (int) $row['duration'],
                    peakRequestsPerMinute: $row['peak'] !== null ? (int) $row['peak'] : null,
                    lastRequestAt: $row['last_request_at'] !== null ? new DateTimeImmutable($row['last_request_at']) : null,
                );
            },
            $rows,
        );
    }

    /**
     * Requests per day and user (the users() keys)
     *
     * @return array<string, array<string, int>> key => [Y-m-d => requests]
     */
    public function daily(ApiUsageWindow $window): array
    {
        $group = sprintf(self::GROUP, 'u');

        /** @var list<array{day: string, grp: string, requests: int|string}> $rows */
        $rows = $this->database->executeQuery(
            <<<SQL
SELECT u.day, {$group} AS grp, SUM(u.requests) AS requests
FROM api_usage_day u
WHERE u.day >= :from AND u.day <= :today
GROUP BY 1, 2
ORDER BY 1
SQL,
            self::parameters($window),
        )->fetchAllAssociative();

        $daily = [];

        foreach ($rows as $row) {
            $daily[$row['grp']][$row['day']] = (int) $row['requests'];
        }

        return $daily;
    }

    /**
     * @return list<ApiUsageOperationRow> busiest first; callers = distinct apps and tokens
     */
    public function endpoints(ApiUsageWindow $window): array
    {
        $group = sprintf(self::GROUP, 'u');

        /** @var list<array{operation: string, requests: int|string, failed: null|int|string, too_many: null|int|string, duration: int|string, callers: int|string}> $rows */
        $rows = $this->database->executeQuery(
            <<<SQL
SELECT
    u.operation,
    SUM(u.requests) AS requests,
    SUM(u.requests) FILTER (WHERE u.status_class IN ('4xx', '429', '5xx')) AS failed,
    SUM(u.requests) FILTER (WHERE u.status_class = '429') AS too_many,
    SUM(u.duration_ms_total) AS duration,
    COUNT(DISTINCT {$group}) AS callers
FROM api_usage_day u
WHERE u.day >= :from AND u.day <= :today
GROUP BY u.operation
ORDER BY requests DESC, u.operation
SQL,
            self::parameters($window),
        )->fetchAllAssociative();

        return array_map(
            static fn (array $row): ApiUsageOperationRow => new ApiUsageOperationRow(
                operation: $row['operation'],
                requests: (int) $row['requests'],
                failed: (int) $row['failed'],
                tooManyRequests: (int) $row['too_many'],
                durationMsTotal: (int) $row['duration'],
                callers: (int) $row['callers'],
            ),
            $rows,
        );
    }

    /**
     * @return array{from: string, today: string}
     */
    private static function parameters(ApiUsageWindow $window): array
    {
        return [
            'from' => $window->from()->format('Y-m-d'),
            'today' => $window->today->format('Y-m-d'),
        ];
    }
}
