<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\RevokeGiftVouchersOfPayment;
use SpeedPuzzling\Web\Repository\VoucherPurchaseRepository;
use SpeedPuzzling\Web\Services\GiftVoucher\GiftVoucherReferralPayout;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/gift-vouchers.md "Refunds and disputes": the money went back, so the unused vouchers stop working.
 * A voucher already redeemed stays - its months are in somebody's membership - and a person is told (warning).
 * A partial refund (a goodwill gesture, one of several vouchers) revokes nothing on its own.
 */
#[AsMessageHandler]
readonly final class RevokeGiftVouchersOfPaymentHandler
{
    public function __construct(
        private VoucherPurchaseRepository $voucherPurchaseRepository,
        private GiftVoucherReferralPayout $giftVoucherReferralPayout,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return bool whether the payment belongs to a gift voucher purchase
     */
    public function __invoke(RevokeGiftVouchersOfPayment $message): bool
    {
        $purchase = $this->voucherPurchaseRepository->findByPaymentIntentId($message->paymentIntentId);

        // Refunds of subscription invoices come this way too
        if ($purchase === null) {
            return false;
        }

        if (!$message->wholePayment) {
            $this->logger->warning('Gift voucher payment partly refunded - no voucher revoked, decide by hand', [
                'voucher_purchase_id' => $purchase->id->toString(),
                'payment_intent_id' => $message->paymentIntentId,
                'reason' => $message->reason,
            ]);

            return true;
        }

        $now = $this->clock->now();
        $purchase->markRefunded($now);

        $revoked = [];
        $alreadyRedeemed = [];

        foreach ($this->voucherPurchaseRepository->vouchersOf($purchase) as $voucher) {
            if ($voucher->revoke($now)) {
                $revoked[] = $voucher->id->toString();
            } elseif ($voucher->isUsed()) {
                $alreadyRedeemed[] = $voucher->id->toString();
            }
        }

        $payoutTakenBack = $this->giftVoucherReferralPayout->takeBack($purchase);

        $context = [
            'referral_payout' => $payoutTakenBack,
            'voucher_purchase_id' => $purchase->id->toString(),
            'payment_intent_id' => $message->paymentIntentId,
            'reason' => $message->reason,
            'revoked_voucher_ids' => $revoked,
            'redeemed_voucher_ids' => $alreadyRedeemed,
        ];

        if ($alreadyRedeemed !== [] || $payoutTakenBack === 'already_paid') {
            $this->logger->warning('Gift voucher payment returned, but some vouchers were already redeemed or the referral share was already paid out', $context);
        } else {
            $this->logger->info('Gift vouchers revoked after the payment was returned', $context);
        }

        return true;
    }
}
