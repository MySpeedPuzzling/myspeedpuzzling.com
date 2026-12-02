<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StoreSubscriptionNotFound;

/**
 * The admins' view of the store subscription ledger (H §14, V1-PLAN §1 point 8): counts by store, environment and
 * state, the rows (with player, last notification) and one row's notification history and last store snapshot.
 */
readonly final class GetAdminStoreSubscriptions
{
    public const int LIST_LIMIT = 300;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<array{store: string, environment: string, state: string, subscriptions: int}>
     */
    public function counts(): array
    {
        /** @var list<array{store: string, environment: string, state: string, subscriptions: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT store, environment, state, COUNT(*) AS subscriptions
FROM store_subscription
GROUP BY store, environment, state
ORDER BY store, environment, state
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
     *     auto_renew: bool,
     *     expires_at: null|string,
     *     conflict: null|string,
     *     shared_ownership: bool,
     *     last_synced_at: string,
     *     acknowledged_at: null|string,
     *     player_id: null|string,
     *     player_name: null|string,
     *     player_code: null|string,
     *     writes_membership: bool,
     *     last_notification_type: null|string,
     *     last_notification_at: null|string,
     *     last_notification_outcome: null|string,
     * }>
     */
    public function rows(bool $onlyConflicts, null|string $environment): array
    {
        $conditions = ['TRUE'];
        $parameters = [];

        if ($onlyConflicts) {
            $conditions[] = 's.conflict IS NOT NULL';
        }

        if ($environment !== null) {
            $conditions[] = 's.environment = :environment';
            $parameters['environment'] = $environment;
        }

        $where = implode(' AND ', $conditions);
        $limit = self::LIST_LIMIT;

        /** @var list<array{id: string, store: string, environment: string, state: string, plan: null|string, product_id: string, auto_renew: bool, expires_at: null|string, conflict: null|string, shared_ownership: bool, last_synced_at: string, acknowledged_at: null|string, player_id: null|string, player_name: null|string, player_code: null|string, writes_membership: bool, last_notification_type: null|string, last_notification_at: null|string, last_notification_outcome: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    s.id, s.store, s.environment, s.state, s.plan, s.product_id, s.auto_renew, s.expires_at, s.conflict,
    s.shared_ownership, s.last_synced_at, s.acknowledged_at,
    p.id AS player_id, p.name AS player_name, p.code AS player_code,
    EXISTS (SELECT 1 FROM membership m WHERE m.store_subscription_id = s.id) AS writes_membership,
    n.type AS last_notification_type, n.received_at AS last_notification_at, n.outcome AS last_notification_outcome
FROM store_subscription s
LEFT JOIN player p ON p.id = s.player_id
LEFT JOIN LATERAL (
    SELECT sn.type, sn.received_at, sn.outcome
    FROM store_notification sn
    WHERE sn.store = s.store AND sn.store_key = s.store_key
    ORDER BY sn.received_at DESC
    LIMIT 1
) n ON TRUE
WHERE {$where}
ORDER BY s.updated_at DESC
LIMIT {$limit}
SQL, $parameters);

        return $rows;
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
    s.started_at, s.created_at, s.last_synced_at, s.last_snapshot, s.owner_history,
    p.id AS player_id, p.name AS player_name, p.code AS player_code,
    EXISTS (SELECT 1 FROM membership m WHERE m.store_subscription_id = s.id) AS writes_membership
FROM store_subscription s
LEFT JOIN player p ON p.id = s.player_id
WHERE s.id = :id
SQL, ['id' => $id]);

        if ($row === false) {
            throw new StoreSubscriptionNotFound();
        }

        /** @var array{id: string, store: string, store_key: string, environment: string, state: string, plan: null|string, product_id: string, base_plan_id: null|string, auto_renew: bool, expires_at: null|string, grace_expires_at: null|string, revoked_at: null|string, revocation_reason: null|string, offer_phase: null|string, offer_ends_at: null|string, access_granted_at: null|string, acknowledged_at: null|string, conflict: null|string, shared_ownership: bool, linked_store_key: null|string, replaced_by_id: null|string, started_at: null|string, created_at: string, last_synced_at: string, last_snapshot: null|string, owner_history: null|string, player_id: null|string, player_name: null|string, player_code: null|string, writes_membership: bool} $row */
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
