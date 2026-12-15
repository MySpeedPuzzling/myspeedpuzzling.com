<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\StoreSubscriptionNotice;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreSubscriptionConflict;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;

/**
 * The player's store subscriptions that do NOT write the membership but still matter to them (H §13.2) - the
 * membership row only knows its writer, so without this a conflict the attach answer reported would vanish on the next
 * page load:
 * - a purchase waiting for approval (Ask to Buy, SCA, a slow card) - no membership row exists yet;
 * - a living subscription bought next to a living Stripe one (`stripe_alive`) or next to another store's
 *   (`other_store_alive`) - the player pays twice; Apple cannot be refunded by us, Google refunds it itself.
 */
readonly final class GetStoreSubscriptionNotices
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<StoreSubscriptionNotice>
     */
    public function forPlayer(string $playerId): array
    {
        if (Uuid::isValid($playerId) === false) {
            return [];
        }

        /** @var list<array{store: string, state: string, conflict: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT store_subscription.store, store_subscription.state, store_subscription.conflict
FROM store_subscription
WHERE store_subscription.player_id = :playerId
    AND NOT EXISTS (
        SELECT 1 FROM membership
        WHERE membership.player_id = store_subscription.player_id
            AND membership.store_subscription_id = store_subscription.id
    )
    AND (
        store_subscription.state = :pending
        OR (
            store_subscription.state IN (:alive)
            AND store_subscription.conflict IN (:conflicts)
        )
    )
ORDER BY store_subscription.updated_at DESC
SQL,
            [
                'playerId' => $playerId,
                'pending' => StoreSubscriptionState::Pending->value,
                'alive' => [StoreSubscriptionState::Active->value, StoreSubscriptionState::Grace->value, StoreSubscriptionState::BillingRetry->value],
                'conflicts' => [StoreSubscriptionConflict::StripeAlive->value, StoreSubscriptionConflict::OtherStoreAlive->value, StoreSubscriptionConflict::DiscountNotAllowed->value],
            ],
            [
                'alive' => ArrayParameterType::STRING,
                'conflicts' => ArrayParameterType::STRING,
            ],
        );

        $notices = [];

        foreach ($rows as $row) {
            $store = StoreKind::tryFrom($row['store']);

            if ($store === null) {
                continue;
            }

            $notices[] = new StoreSubscriptionNotice(
                store: $store,
                pending: $row['state'] === StoreSubscriptionState::Pending->value,
                conflict: StoreSubscriptionConflict::tryFrom($row['conflict'] ?? ''),
            );
        }

        return $notices;
    }
}
