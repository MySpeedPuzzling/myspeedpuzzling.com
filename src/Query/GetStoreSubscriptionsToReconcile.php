<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;

/**
 * What the daily store reconcile (H §12.7, ReconcileStoreSubscriptions) reads again from the stores, and what it warns
 * about (H §12.8) - each row once (`warned_at`, review S6). Ledger rows only - no player identity. Every method takes the
 * stores the run covers (`--store`), so a Google-only run neither reads nor warns about App Store rows.
 */
readonly final class GetStoreSubscriptionsToReconcile
{
    /** H §12.7: rows whose period ends or ended within this many days are read again */
    public const int EXPIRY_WINDOW_DAYS = 3;

    /** A notification that failed (or stuck mid-way) within this many days is retried through its subscription */
    public const int FAILED_NOTIFICATION_DAYS = 7;

    /** Google answers a purchase token only "until 60 days after expiration" (H §12.7) */
    public const int GOOGLE_TOKEN_DAYS_AFTER_EXPIRY = 60;

    /** H §12.6 / §12.8: unacknowledged, unmapped or pending this long is a warning */
    public const int WARNING_AFTER_HOURS = 48;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Ledger rows to read again: periods ending or just ended (a missed renewal or expiry notification), purchases that
     * may still change on their own (pending, grace, billing retry), Google purchases that still need the acknowledgement
     * (it is sent after a sync that finds them unacknowledged), and every subscription a recent notification failed for -
     * also one whose first sync failed before it had a ledger row.
     *
     * @param list<StoreKind> $stores
     *
     * @return list<array{store: StoreKind, store_key: string, environment: null|StoreEnvironment}>
     */
    public function candidates(DateTimeImmutable $now, bool $acceptSandbox, array $stores): array
    {
        if ($stores === []) {
            return [];
        }

        $acknowledgeable = self::acknowledgeable($acceptSandbox);
        $query = <<<SQL
SELECT s.store, s.store_key, s.environment
FROM store_subscription s
WHERE (
        s.state IN ('pending', 'grace', 'billing_retry')
        OR s.expires_at BETWEEN :windowFrom AND :windowTo
        -- "Active" but past its expiry: renewals we missed while the cron did not run (review S6)
        OR (s.state = 'active' AND s.expires_at < :windowFrom)
        OR (s.store = 'google_play' AND s.acknowledged_at IS NULL AND s.state IN ('active', 'grace') AND {$acknowledgeable})
        OR EXISTS (
            SELECT 1 FROM store_notification n
            WHERE n.store = s.store AND n.store_key = s.store_key AND n.received_at >= :failedSince
                AND (n.outcome = 'failed' OR (n.outcome IS NULL AND n.received_at < :stuckBefore))
        )
    )
    AND NOT (s.store = 'google_play' AND s.expires_at < :googleTokenGoneBefore)
    AND s.store IN (:stores)
UNION
SELECT n.store, n.store_key, n.environment
FROM store_notification n
WHERE n.store_key IS NOT NULL
    AND n.received_at >= :failedSince
    AND (n.outcome = 'failed' OR (n.outcome IS NULL AND n.received_at < :stuckBefore))
    AND NOT EXISTS (SELECT 1 FROM store_subscription s WHERE s.store = n.store AND s.store_key = n.store_key)
    AND n.store IN (:stores)
ORDER BY store, store_key
SQL;

        /** @var list<array{store: string, store_key: string, environment: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative($query, [
            'windowFrom' => $this->format($now->modify(sprintf('-%d days', self::EXPIRY_WINDOW_DAYS))),
            'windowTo' => $this->format($now->modify(sprintf('+%d days', self::EXPIRY_WINDOW_DAYS))),
            'failedSince' => $this->format($now->modify(sprintf('-%d days', self::FAILED_NOTIFICATION_DAYS))),
            'stuckBefore' => $this->format($now->modify('-10 minutes')),
            'googleTokenGoneBefore' => $this->format($now->modify(sprintf('-%d days', self::GOOGLE_TOKEN_DAYS_AFTER_EXPIRY))),
            'stores' => self::values($stores),
        ], ['stores' => ArrayParameterType::STRING]);

        $candidates = [];
        $seen = [];

        foreach ($rows as $row) {
            // One read per subscription, whichever environment a notification named
            $key = $row['store'] . '|' . $row['store_key'];

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $candidates[] = [
                'store' => StoreKind::from($row['store']),
                'store_key' => $row['store_key'],
                'environment' => $row['environment'] !== null ? StoreEnvironment::from($row['environment']) : null,
            ];
        }

        return $candidates;
    }

    /**
     * Google purchases that give access but were not acknowledged for 48 hours - Google refunds an unacknowledged purchase
     * after three days (H §12.6).
     *
     * @param list<StoreKind> $stores
     *
     * @return list<string> ledger row ids
     */
    public function unacknowledgedTooLong(DateTimeImmutable $now, bool $acceptSandbox, array $stores): array
    {
        if (!in_array(StoreKind::GooglePlay, $stores, true)) {
            return [];
        }

        $acknowledgeable = self::acknowledgeable($acceptSandbox, '');

        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            "SELECT id FROM store_subscription WHERE store = 'google_play' AND acknowledged_at IS NULL AND state IN ('active', 'grace') AND {$acknowledgeable} AND access_granted_at < :before AND warned_at IS NULL ORDER BY id",
            ['before' => $this->format($now->modify(sprintf('-%d hours', self::WARNING_AFTER_HOURS)))],
        );

        return $ids;
    }

    /**
     * Paid subscriptions no player matches (no account token of ours, never attached) for 48 hours - support has to
     * assign them (H §12.5, §12.8).
     *
     * @param list<StoreKind> $stores
     *
     * @return list<string> ledger row ids
     */
    public function unmappedTooLong(DateTimeImmutable $now, array $stores): array
    {
        if ($stores === []) {
            return [];
        }

        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            "SELECT id FROM store_subscription WHERE conflict = 'unknown_account' AND state IN ('active', 'grace', 'billing_retry') AND created_at < :before AND warned_at IS NULL AND store IN (:stores) ORDER BY id",
            ['before' => $this->format($now->modify(sprintf('-%d hours', self::WARNING_AFTER_HOURS))), 'stores' => self::values($stores)],
            ['stores' => ArrayParameterType::STRING],
        );

        return $ids;
    }

    /**
     * Purchases still pending (Ask to Buy, SCA, a slow card) 48 hours after we first saw them (H §12.6).
     *
     * @param list<StoreKind> $stores
     *
     * @return list<string> ledger row ids
     */
    public function pendingTooLong(DateTimeImmutable $now, array $stores): array
    {
        if ($stores === []) {
            return [];
        }

        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            "SELECT id FROM store_subscription WHERE state = 'pending' AND created_at < :before AND warned_at IS NULL AND store IN (:stores) ORDER BY id",
            ['before' => $this->format($now->modify(sprintf('-%d hours', self::WARNING_AFTER_HOURS))), 'stores' => self::values($stores)],
            ['stores' => ArrayParameterType::STRING],
        );

        return $ids;
    }

    /**
     * The Google purchases we acknowledge (the record's `shouldAcknowledge`): mapped to a player, no conflict, the
     * player's own, an accepted environment. The rest is left unacknowledged on purpose - Google refunds it.
     */
    private static function acknowledgeable(bool $acceptSandbox, string $alias = 's.'): string
    {
        return sprintf(
            "%1\$splayer_id IS NOT NULL AND %1\$sconflict IS NULL AND %1\$sshared_ownership = false%2\$s",
            $alias,
            $acceptSandbox ? '' : sprintf(" AND %senvironment = 'production'", $alias),
        );
    }

    /**
     * @param list<StoreKind> $stores
     *
     * @return list<string>
     */
    private static function values(array $stores): array
    {
        return array_map(static fn (StoreKind $store): string => $store->value, $stores);
    }

    private function format(DateTimeImmutable $moment): string
    {
        // The ledger's timestamp(0) columns hold UTC (H §10)
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
