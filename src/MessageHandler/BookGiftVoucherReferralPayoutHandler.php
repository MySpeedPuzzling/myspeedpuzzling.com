<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\BookGiftVoucherReferralPayout;
use SpeedPuzzling\Web\Repository\VoucherPurchaseRepository;
use SpeedPuzzling\Web\Services\GiftVoucher\GiftVoucherReferralPayout;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class BookGiftVoucherReferralPayoutHandler
{
    public function __construct(
        private VoucherPurchaseRepository $voucherPurchaseRepository,
        private GiftVoucherReferralPayout $giftVoucherReferralPayout,
    ) {
    }

    public function __invoke(BookGiftVoucherReferralPayout $message): void
    {
        $purchase = $this->voucherPurchaseRepository->findByCheckoutSessionId($message->checkoutSessionId);

        // Not recorded yet: recording books the share itself (the referral is in place by then)
        if ($purchase !== null) {
            $this->giftVoucherReferralPayout->book($purchase);
        }
    }
}
