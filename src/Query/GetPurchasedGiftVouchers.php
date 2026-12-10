<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\PurchasedGiftVoucher;

/**
 * The gift vouchers a player bought (docs/features/gift-vouchers.md "Membership page"). Selects nothing about the
 * player who redeemed one - the buyer sees "redeemed on …" only.
 */
readonly final class GetPurchasedGiftVouchers
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<PurchasedGiftVoucher> newest purchase first
     */
    public function ofBuyer(string $playerId): array
    {
        return $this->fetch('vp.player_id = :playerId', ['playerId' => $playerId], $playerId);
    }

    /**
     * The vouchers of one checkout, only when the player bought them (the success page)
     *
     * @return list<PurchasedGiftVoucher>
     */
    public function ofCheckout(string $playerId, string $checkoutSessionId): array
    {
        return $this->fetch(
            'vp.player_id = :playerId AND vp.stripe_checkout_session_id = :sessionId',
            ['playerId' => $playerId, 'sessionId' => $checkoutSessionId],
            $playerId,
        );
    }

    /**
     * @param array<string, string> $parameters
     * @return list<PurchasedGiftVoucher>
     */
    private function fetch(string $condition, array $parameters, string $playerId): array
    {
        if (Uuid::isValid($playerId) === false) {
            return [];
        }

        $query = <<<SQL
SELECT
    v.id AS voucher_id,
    v.code,
    v.months_value,
    v.valid_until,
    vp.paid_at,
    v.used_at,
    v.revoked_at
FROM voucher_purchase vp
INNER JOIN voucher v ON v.purchase_id = vp.id
WHERE {$condition}
ORDER BY vp.paid_at DESC, v.created_at, v.code
SQL;

        /**
         * @var list<array{
         *     voucher_id: string,
         *     code: string,
         *     months_value: int,
         *     valid_until: string,
         *     paid_at: string,
         *     used_at: null|string,
         *     revoked_at: null|string,
         * }> $rows
         */
        $rows = $this->database->executeQuery($query, $parameters)->fetchAllAssociative();

        return array_map(PurchasedGiftVoucher::fromDatabaseRow(...), $rows);
    }
}
