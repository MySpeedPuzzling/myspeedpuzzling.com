<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StoreSubscriptionNotFound;
use SpeedPuzzling\Web\Value\MembershipPlan;

/**
 * The admins' view of the store subscription ledger (H §14, V1-PLAN §1 point 8): what the summary tiles count, the
 * rows (with player) and one row's notification history and last store snapshot. Plain-word statuses:
 * StoreSubscriptionAdminStatus.
 */
readonly final class GetAdminStoreSubscriptions
{
    public const int LIST_LIMIT = 300;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * A row an admin should look at: a conflict, a Family Sharing purchase, or a Google purchase with access that our
     * server has not acknowledged yet (Google refunds it after 3 days). The "Needs a look" tile and filter both use it.
     */
    private const string NEEDS_ATTENTION = <<<SQL
(s.conflict IS NOT NULL OR s.shared_ownership OR (s.store = 'google_play' AND s.acknowledged_at IS NULL AND s.state IN ('active', 'grace')))
SQL;

    /**
     * A test purchase: bought in a test app (environment `sandbox`), or a real-card purchase an admin marked as a test
     */
    private const string IS_TEST = <<<SQL
(s.environment = 'sandbox' OR s.marked_as_test_at IS NOT NULL)
SQL;

    /**
     * Every row's status ingredients, grouped (the ledger stays small: one row per purchase chain) - the summary tiles
     * count these, never the capped list.
     *
     * @return list<array{store: string, is_test: bool, state: string, auto_renew: bool, offer_phase: null|string, conflict: null|string, shared_ownership: bool, needs_attention: bool, subscriptions: int}>
     */
    public function summary(): array
    {
        $needsAttention = self::NEEDS_ATTENTION;
        $isTest = self::IS_TEST;

        /** @var list<array{store: string, is_test: bool, state: string, auto_renew: bool, offer_phase: null|string, conflict: null|string, shared_ownership: bool, needs_attention: bool, subscriptions: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT s.store, {$isTest} AS is_test, s.state, s.auto_renew, s.offer_phase, s.conflict, s.shared_ownership,
    {$needsAttention} AS needs_attention, COUNT(*) AS subscriptions
FROM store_subscription s
GROUP BY 1, 2, 3, 4, 5, 6, 7, 8
ORDER BY 1, 2, 3
SQL);

        return array_map(
            static fn (array $row): array => [...$row, 'subscriptions' => (int) $row['subscriptions']],
            $rows,
        );
    }

    /**
     * @return list<array{
     *     id: string,
     *     store: string,
     *     environment: string,
     *     state: string,
     *     plan: null|string,
     *     product_id: string,
     *     discount_percent: null|int,
     *     auto_renew: bool,
     *     offer_phase: null|string,
     *     expires_at: null|string,
     *     grace_expires_at: null|string,
     *     revoked_at: null|string,
     *     conflict: null|string,
     *     shared_ownership: bool,
     *     marked_as_test_at: null|string,
     *     needs_attention: bool,
     *     unacknowledged: bool,
     *     player_id: null|string,
     *     player_name: null|string,
     *     player_code: null|string,
     *     player_registered_at: null|string,
     *     player_registered_from: null|string,
     *     created_at: string,
     * }>
     */
    public function rows(bool $onlyNeedingAttention, bool $testPurchases): array
    {
        $needsAttention = self::NEEDS_ATTENTION;
        $conditions = [$testPurchases ? self::IS_TEST : 'NOT ' . self::IS_TEST];

        if ($onlyNeedingAttention) {
            $conditions[] = $needsAttention;
        }

        $where = implode(' AND ', $conditions);
        $limit = self::LIST_LIMIT;

        /** @var list<array{id: string, store: string, environment: string, state: string, plan: null|string, product_id: string, discount_percent: null|int, auto_renew: bool, offer_phase: null|string, expires_at: null|string, grace_expires_at: null|string, revoked_at: null|string, conflict: null|string, shared_ownership: bool, marked_as_test_at: null|string, needs_attention: bool, unacknowledged: bool, player_id: null|string, player_name: null|string, player_code: null|string, player_registered_at: null|string, player_registered_from: null|string, created_at: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    s.id, s.store, s.environment, s.state, s.plan, s.product_id, s.discount_percent, s.auto_renew, s.offer_phase,
    s.expires_at, s.grace_expires_at, s.revoked_at, s.conflict, s.shared_ownership, s.marked_as_test_at, s.created_at,
    {$needsAttention} AS needs_attention,
    (s.store = 'google_play' AND s.acknowledged_at IS NULL AND s.state IN ('active', 'grace')) AS unacknowledged,
    p.id AS player_id, p.name AS player_name, p.code AS player_code, p.registered_at AS player_registered_at, p.registered_from AS player_registered_from
FROM store_subscription s
LEFT JOIN player p ON p.id = s.player_id
WHERE {$where}
ORDER BY s.created_at DESC, s.id DESC
LIMIT {$limit}
SQL);

        return $rows;
    }

    /**
     * New store subscriptions per UTC day in [$from, $to] by plan, for the chart: a purchase chain counts on the day its
     * row was created. A Google token that replaced an older one (plan change, resubscribe - `linked_store_key`) is the
     * same membership going on, not a new one. `before` = such chains created before $from (the cumulative line's start).
     *
     * @return array{before: int, days: list<array{day: string, monthly: int, yearly: int, other: int}>}
     */
    public function newPerDay(DateTimeImmutable $from, DateTimeImmutable $to, bool $testPurchases): array
    {
        $isTest = ($testPurchases ? '' : 'NOT ') . self::IS_TEST;
        $params = [
            'from' => $from->format('Y-m-d 00:00:00'),
            'to' => $to->modify('+1 day')->format('Y-m-d 00:00:00'),
            'monthly' => MembershipPlan::Monthly->value,
            'yearly' => MembershipPlan::Yearly->value,
        ];

        /** @var list<array{day: string, monthly: int|string, yearly: int|string, other: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    TO_CHAR(s.created_at, 'YYYY-MM-DD') AS day,
    COUNT(*) FILTER (WHERE s.plan = :monthly) AS monthly,
    COUNT(*) FILTER (WHERE s.plan = :yearly) AS yearly,
    COUNT(*) FILTER (WHERE s.plan IS NULL OR s.plan NOT IN (:monthly, :yearly)) AS other
FROM store_subscription s
WHERE {$isTest} AND s.linked_store_key IS NULL AND s.created_at >= :from AND s.created_at < :to
GROUP BY 1
ORDER BY 1
SQL, $params);

        $before = $this->database->fetchOne(<<<SQL
SELECT COUNT(*) FROM store_subscription s
WHERE {$isTest} AND s.linked_store_key IS NULL AND s.created_at < :from
SQL, ['from' => $params['from']]);

        return [
            'before' => is_numeric($before) ? (int) $before : 0,
            'days' => array_map(
                static fn (array $row): array => [
                    'day' => $row['day'],
                    'monthly' => (int) $row['monthly'],
                    'yearly' => (int) $row['yearly'],
                    'other' => (int) $row['other'],
                ],
                $rows,
            ),
        ];
    }

    /**
     * @return array{
     *     id: string,
     *     store: string,
     *     store_key: string,
     *     environment: string,
     *     state: string,
     *     plan: null|string,
     *     product_id: string,
     *     base_plan_id: null|string,
     *     auto_renew: bool,
     *     expires_at: null|string,
     *     grace_expires_at: null|string,
     *     revoked_at: null|string,
     *     revocation_reason: null|string,
     *     offer_phase: null|string,
     *     offer_ends_at: null|string,
     *     access_granted_at: null|string,
     *     acknowledged_at: null|string,
     *     conflict: null|string,
     *     shared_ownership: bool,
     *     linked_store_key: null|string,
     *     replaced_by_id: null|string,
     *     started_at: null|string,
     *     created_at: string,
     *     last_synced_at: string,
     *     last_snapshot: null|string,
     *     owner_history: null|string,
     *     discount_percent: null|int,
     *     marked_as_test_at: null|string,
     *     player_id: null|string,
     *     player_name: null|string,
     *     player_code: null|string,
     *     writes_membership: bool,
     * }
     *
     * @throws StoreSubscriptionNotFound
     */
    public function detail(string $id): array
    {
        if (!Uuid::isValid($id)) {
            throw new StoreSubscriptionNotFound();
        }

        $row = $this->database->fetchAssociative(<<<SQL
SELECT
    s.id, s.store, s.store_key, s.environment, s.state, s.plan, s.product_id, s.base_plan_id, s.auto_renew,
    s.expires_at, s.grace_expires_at, s.revoked_at, s.revocation_reason, s.offer_phase, s.offer_ends_at,
    s.access_granted_at, s.acknowledged_at, s.conflict, s.shared_ownership, s.linked_store_key, s.replaced_by_id,
    s.started_at, s.created_at, s.last_synced_at, s.last_snapshot, s.owner_history, s.discount_percent, s.marked_as_test_at,
    p.id AS player_id, p.name AS player_name, p.code AS player_code,
    EXISTS (SELECT 1 FROM membership m WHERE m.store_subscription_id = s.id) AS writes_membership
FROM store_subscription s
LEFT JOIN player p ON p.id = s.player_id
WHERE s.id = :id
SQL, ['id' => $id]);

        if ($row === false) {
            throw new StoreSubscriptionNotFound();
        }

        /** @var array{id: string, store: string, store_key: string, environment: string, state: string, plan: null|string, product_id: string, base_plan_id: null|string, auto_renew: bool, expires_at: null|string, grace_expires_at: null|string, revoked_at: null|string, revocation_reason: null|string, offer_phase: null|string, offer_ends_at: null|string, access_granted_at: null|string, acknowledged_at: null|string, conflict: null|string, shared_ownership: bool, linked_store_key: null|string, replaced_by_id: null|string, started_at: null|string, created_at: string, last_synced_at: string, last_snapshot: null|string, owner_history: null|string, discount_percent: null|int, marked_as_test_at: null|string, player_id: null|string, player_name: null|string, player_code: null|string, writes_membership: bool} $row */
        return $row;
    }

    /**
     * @return list<array{type: string, subtype: null|string, environment: null|string, signed_at: null|string, received_at: string, processed_at: null|string, outcome: null|string}>
     */
    public function notifications(string $store, string $storeKey): array
    {
        /** @var list<array{type: string, subtype: null|string, environment: null|string, signed_at: null|string, received_at: string, processed_at: null|string, outcome: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT type, subtype, environment, signed_at, received_at, processed_at, outcome
FROM store_notification
WHERE store = :store AND store_key = :storeKey
ORDER BY received_at DESC
LIMIT 100
SQL, ['store' => $store, 'storeKey' => $storeKey]);

        return $rows;
    }
}
