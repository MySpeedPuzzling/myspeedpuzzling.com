<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\MembershipNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Results\PlayerMembership;

readonly final class GetPlayerMembership
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @throws MembershipNotFound
     */
    public function byId(string $playerId): PlayerMembership
    {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $query = <<<SQL
SELECT
    membership.stripe_subscription_id,
    membership.ends_at,
    membership.billing_period_ends_at,
    membership.granted_until,
    membership.trial_ends_at,
    membership.stripe_price_lookup_key,
    membership.scheduled_price_lookup_key,
    membership.scheduled_price_change_at,
    discount_voucher.percentage_discount AS discount_percent,
    discount_voucher.code AS discount_voucher_code,
    store_subscription.store,
    store_subscription.state AS store_state,
    EXISTS (
        SELECT 1 FROM store_subscription had
        WHERE had.player_id = membership.player_id AND had.access_granted_at IS NOT NULL
    ) AS had_store_subscription
FROM membership
LEFT JOIN voucher discount_voucher
    ON discount_voucher.stripe_coupon_id = membership.stripe_discount_coupon_id
    AND discount_voucher.voucher_type = 'percentage_discount'
LEFT JOIN store_subscription ON store_subscription.id = membership.store_subscription_id
WHERE membership.player_id = :playerId
LIMIT 1
SQL;

        /**
         * @var false|array{
         *     stripe_subscription_id: null|string,
         *     ends_at: null|string,
         *     billing_period_ends_at: null|string,
         *     granted_until: null|string,
         *     trial_ends_at: null|string,
         *     discount_percent: null|int,
         *     discount_voucher_code: null|string,
         *     stripe_price_lookup_key: null|string,
         *     scheduled_price_lookup_key: null|string,
         *     scheduled_price_change_at: null|string,
         *     store: null|string,
         *     store_state: null|string,
         *     had_store_subscription: bool|int|string,
         * } $row
         */
        $row = $this->database
            ->executeQuery($query, [
                'playerId' => $playerId,
            ])
            ->fetchAssociative();

        if (is_array($row) === false) {
            throw new MembershipNotFound();
        }

        return PlayerMembership::fromDatabaseRow($row);
    }
}
