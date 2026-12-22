<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query\Revenue;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;

/**
 * Which store payments of the revenue ledger still need something done for the referral program - what the sync of the
 * ledger hands to BookStoreReferralPayout and TakeBackStoreReferralPayout (docs/features/referral-program.md)
 */
readonly final class GetStoreReferralPayoutWork
{
    /** A payment is tried again this long - later only by hand, so nothing old is ever booked out of the blue */
    private const int BOOKED_WITHIN_DAYS = 3;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Payments of an affiliate's supporter without a share yet. Only ones that reached the ledger once the player was a
     * supporter (the quarter of an hour covers a sync running between the purchase and its referral): what somebody
     * paid before anybody sent them is nobody's.
     *
     * @return list<string> external ids
     */
    public function paymentsToShare(DateTimeImmutable $now): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(<<<SQL
SELECT payment.external_id
FROM revenue_payment payment
INNER JOIN referral ON referral.subscriber_id = payment.player_id
INNER JOIN player affiliate ON affiliate.id = referral.affiliate_player_id
WHERE payment.source IN ('app_store', 'google_play')
    AND payment.amount > 0
    AND payment.recorded_at > :since
    AND payment.recorded_at >= referral.created_at - INTERVAL '15 minutes'
    AND affiliate.referral_program_joined_at IS NOT NULL
    AND affiliate.referral_program_suspended = false
    AND NOT EXISTS (SELECT 1 FROM affiliate_payout WHERE affiliate_payout.stripe_invoice_id = payment.external_id)
    AND NOT EXISTS (SELECT 1 FROM revenue_payment returned WHERE returned.charge_ref = payment.external_id AND returned.kind = 'refund')
ORDER BY payment.paid_at
SQL, ['since' => $now->modify('-' . self::BOOKED_WITHIN_DAYS . ' days')->format('Y-m-d H:i:s')]);

        return $ids;
    }

    /**
     * Returned payments whose share is still to be paid out - and, once, one that was paid out already (a person decides)
     *
     * @return list<string> external ids of the payments
     */
    public function paymentsReturned(DateTimeImmutable $syncStartedAt): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(<<<SQL
SELECT payout.stripe_invoice_id
FROM revenue_payment returned
INNER JOIN affiliate_payout payout ON payout.stripe_invoice_id = returned.charge_ref
WHERE returned.source IN ('app_store', 'google_play')
    AND returned.kind = 'refund'
    AND (payout.status = 'pending' OR returned.recorded_at >= :startedAt)
SQL, ['startedAt' => $syncStartedAt->format('Y-m-d H:i:s')]);

        return $ids;
    }
}
