<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\AffiliatePayout;
use SpeedPuzzling\Web\Exceptions\ReferralNotFound;
use SpeedPuzzling\Web\Message\BookStoreReferralPayout;
use SpeedPuzzling\Web\Repository\AffiliatePayoutRepository;
use SpeedPuzzling\Web\Repository\ReferralRepository;
use SpeedPuzzling\Web\Repository\RevenuePaymentRepository;
use SpeedPuzzling\Web\Services\Referral\StorePayoutAmount;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The rule of a web payment (CreateAffiliatePayoutHandler) for the stores: 10 % of the price the player paid - the
 * store's cut and taxes are ours. The payment's external id takes the place of the Stripe invoice.
 */
#[AsMessageHandler]
readonly final class BookStoreReferralPayoutHandler
{
    public function __construct(
        private RevenuePaymentRepository $revenuePaymentRepository,
        private ReferralRepository $referralRepository,
        private AffiliatePayoutRepository $affiliatePayoutRepository,
        private StorePayoutAmount $storePayoutAmount,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(BookStoreReferralPayout $message): void
    {
        $payment = $this->revenuePaymentRepository->findByExternalId($message->paymentExternalId);

        if ($payment === null || $payment->player === null || $this->affiliatePayoutRepository->existsByStripeInvoiceId($payment->externalId)) {
            return;
        }

        try {
            $referral = $this->referralRepository->getBySubscriberId($payment->player->id->toString());
        } catch (ReferralNotFound) {
            return;
        }

        if (!$referral->affiliatePlayer->isInReferralProgram()) {
            return;
        }

        [$amount, $currency] = $this->storePayoutAmount->of($payment);

        $this->affiliatePayoutRepository->save(new AffiliatePayout(
            id: Uuid::uuid7(),
            affiliatePlayer: $referral->affiliatePlayer,
            referral: $referral,
            stripeInvoiceId: $payment->externalId,
            paymentAmountCents: $amount,
            payoutAmountCents: intdiv($amount * CreateAffiliatePayoutHandler::PAYOUT_PERCENTAGE, 100),
            currency: $currency,
            createdAt: $this->clock->now(),
        ));
    }
}
