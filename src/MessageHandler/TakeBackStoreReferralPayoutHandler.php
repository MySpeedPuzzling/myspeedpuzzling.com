<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\TakeBackStoreReferralPayout;
use SpeedPuzzling\Web\Repository\AffiliatePayoutRepository;
use SpeedPuzzling\Web\Value\PayoutStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class TakeBackStoreReferralPayoutHandler
{
    public function __construct(
        private AffiliatePayoutRepository $affiliatePayoutRepository,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(TakeBackStoreReferralPayout $message): void
    {
        $payout = $this->affiliatePayoutRepository->findByStripeInvoiceId($message->paymentExternalId);

        if ($payout === null) {
            return;
        }

        if ($payout->status === PayoutStatus::Paid) {
            // The money left already - a person decides
            $this->logger->warning('A store payment was refunded after its referral share had been paid out', [
                'payout_id' => $payout->id->toString(),
                'affiliate_player_id' => $payout->affiliatePlayer->id->toString(),
                'payment' => $message->paymentExternalId,
            ]);

            return;
        }

        $this->affiliatePayoutRepository->delete($payout);
    }
}
