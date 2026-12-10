<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\GiftVoucher;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\AffiliatePayout;
use SpeedPuzzling\Web\Entity\VoucherPurchase;
use SpeedPuzzling\Web\Exceptions\ReferralNotFound;
use SpeedPuzzling\Web\MessageHandler\CreateAffiliatePayoutHandler;
use SpeedPuzzling\Web\Repository\AffiliatePayoutRepository;
use SpeedPuzzling\Web\Repository\ReferralRepository;
use SpeedPuzzling\Web\Value\PayoutStatus;

/**
 * The referral program pays its share of a gift purchase too (Jan 2026-12-10, docs/features/gift-vouchers.md), by the
 * rule of a subscription invoice (CreateAffiliatePayoutHandler): the buyer came through a referral and the affiliate is
 * in the program. Booked on the purchase's Stripe invoice (the payout's unique key, the payment intent when Stripe made
 * none); a full refund takes back a payout still pending. Called only by handlers serialized on the purchase's
 * checkout session (RecordGiftVoucherPurchase, BookGiftVoucherReferralPayout).
 */
readonly final class GiftVoucherReferralPayout
{
    public function __construct(
        private ReferralRepository $referralRepository,
        private AffiliatePayoutRepository $affiliatePayoutRepository,
    ) {
    }

    public function book(VoucherPurchase $purchase): void
    {
        $payoutKey = self::payoutKeyOf($purchase);

        if ($purchase->player === null || $payoutKey === null || $purchase->amountTotal <= 0 || $purchase->refundedAt !== null) {
            return;
        }

        try {
            $referral = $this->referralRepository->getBySubscriberId($purchase->player->id->toString());
        } catch (ReferralNotFound) {
            return;
        }

        if (!$referral->affiliatePlayer->isInReferralProgram()) {
            return;
        }

        if ($this->affiliatePayoutRepository->existsByStripeInvoiceId($payoutKey)) {
            return;
        }

        $this->affiliatePayoutRepository->save(new AffiliatePayout(
            id: Uuid::uuid7(),
            affiliatePlayer: $referral->affiliatePlayer,
            referral: $referral,
            stripeInvoiceId: $payoutKey,
            paymentAmountCents: $purchase->amountTotal,
            payoutAmountCents: (int) floor($purchase->amountTotal * CreateAffiliatePayoutHandler::PAYOUT_PERCENTAGE / 100),
            currency: strtoupper($purchase->currency),
            createdAt: $purchase->paidAt,
        ));
    }

    /**
     * @return 'none'|'removed'|'already_paid'
     */
    public function takeBack(VoucherPurchase $purchase): string
    {
        $payoutKey = self::payoutKeyOf($purchase);
        $payout = $payoutKey !== null ? $this->affiliatePayoutRepository->findByStripeInvoiceId($payoutKey) : null;

        if ($payout === null) {
            return 'none';
        }

        // Paid out already: the money left - a person decides (the refund handler warns)
        if ($payout->status === PayoutStatus::Paid) {
            return 'already_paid';
        }

        $this->affiliatePayoutRepository->delete($payout);

        return 'removed';
    }

    private static function payoutKeyOf(VoucherPurchase $purchase): null|string
    {
        return $purchase->stripeInvoiceId ?? $purchase->stripePaymentIntentId;
    }
}
