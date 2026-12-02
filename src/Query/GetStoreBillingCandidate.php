<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

/**
 * Read-only, before a store record (SyncStoreSubscriptionHandler, outside any transaction): the Stripe subscription of
 * the player a store purchase most likely belongs to - so Stripe can be asked whether it still runs before the record
 * decides who writes the membership. The record maps the purchase again under its locks; this is only a hint.
 */
readonly final class GetStoreBillingCandidate
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $accountTokens
     */
    public function stripeSubscriptionId(
        string $store,
        string $storeKey,
        null|string $linkedStoreKey,
        array $accountTokens,
        null|string $claimingPlayerId,
    ): null|string {
        $playerId = $this->database->fetchOne(
            'SELECT player_id FROM store_subscription WHERE store = :store AND store_key IN (:keys) AND player_id IS NOT NULL ORDER BY (store_key = :storeKey) DESC LIMIT 1',
            [
                'store' => $store,
                'keys' => $linkedStoreKey !== null ? [$storeKey, $linkedStoreKey] : [$storeKey],
                'storeKey' => $storeKey,
            ],
            ['keys' => \Doctrine\DBAL\ArrayParameterType::STRING],
        );

        if (!is_string($playerId)) {
            $tokens = array_values(array_filter($accountTokens, static fn (string $token): bool => Uuid::isValid($token)));

            if ($tokens !== []) {
                $playerId = $this->database->fetchOne(
                    'SELECT id FROM player WHERE store_account_token IN (:tokens) LIMIT 1',
                    ['tokens' => array_map(strtolower(...), $tokens)],
                    ['tokens' => \Doctrine\DBAL\ArrayParameterType::STRING],
                );
            }
        }

        if (!is_string($playerId)) {
            $playerId = $claimingPlayerId;
        }

        if ($playerId === null || Uuid::isValid($playerId) === false) {
            return null;
        }

        $stripeSubscriptionId = $this->database->fetchOne(
            'SELECT stripe_subscription_id FROM membership WHERE player_id = :playerId',
            ['playerId' => $playerId],
        );

        return is_string($stripeSubscriptionId) ? $stripeSubscriptionId : null;
    }
}
