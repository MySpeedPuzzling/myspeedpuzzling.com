<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\RevenuePayment;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RecordRevenuePayments;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\RevenuePaymentRepository;
use SpeedPuzzling\Web\Repository\StripeSubscriptionRecordRepository;
use SpeedPuzzling\Web\Repository\VoucherPurchaseRepository;
use SpeedPuzzling\Web\Value\Revenue\RevenuePaymentFacts;
use SpeedPuzzling\Web\Value\Revenue\RevenuePaymentKind;
use SpeedPuzzling\Web\Value\Revenue\RevenueSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/revenue.md "The ledger": a row is written once per external id and its facts refreshed after. Decided
 * here, not by the readers: a Stripe charge of a gift voucher's Checkout is a `voucher`; a store payment is `new` when
 * its subscription has no earlier one; money back takes the subscription, plan and player of the payment it returns, and
 * its share of the tax.
 */
#[AsMessageHandler]
readonly final class RecordRevenuePaymentsHandler
{
    public function __construct(
        private RevenuePaymentRepository $paymentRepository,
        private StripeSubscriptionRecordRepository $subscriptionRecordRepository,
        private VoucherPurchaseRepository $voucherPurchaseRepository,
        private PlayerRepository $playerRepository,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordRevenuePayments $message): void
    {
        foreach ($message->payments as $facts) {
            $payment = $this->paymentRepository->findByExternalId($facts->externalId);
            $original = $facts->kind->isMoneyBack() && $facts->chargeRef !== null ? $this->paymentRepository->findPaymentOfCharge($facts->chargeRef) : null;
            $kind = $this->kind($facts, $payment);
            $subscriptionRef = $facts->subscriptionRef ?? ($original !== null ? $original->subscriptionRef : null);
            $interval = $facts->billingInterval ?? ($original !== null ? $original->billingInterval : null) ?? $this->stripeInterval($facts, $subscriptionRef);
            $player = $this->player($facts) ?? ($original !== null ? $original->player : null);
            $taxCzk = $facts->taxCzk;

            // Stripe's refund names no tax: it gives back as much of it as of the price
            if ($original !== null && $facts->source === RevenueSource::Stripe && $original->amountCzk > 0) {
                $taxCzk = (int) round($facts->amountCzk * $original->taxCzk / $original->amountCzk);
            }

            if ($payment === null) {
                $this->paymentRepository->save(new RevenuePayment(
                    id: Uuid::uuid7(),
                    externalId: $facts->externalId,
                    source: $facts->source,
                    platform: $facts->source->platform(),
                    kind: $kind,
                    paidAt: $facts->paidAt,
                    amount: $facts->amount,
                    currency: $facts->currency,
                    amountCzk: $facts->amountCzk,
                    feeCzk: $facts->feeCzk,
                    billingInterval: $interval,
                    subscriptionRef: $subscriptionRef,
                    chargeRef: $facts->chargeRef,
                    player: $player,
                    recordedAt: $this->clock->now(),
                    taxCzk: $taxCzk,
                    country: $facts->country,
                ));
                // The next row of the batch may be this payment's refund, or the next payment of its subscription
                $this->entityManager->flush();
                continue;
            }

            $payment->kind = $kind;
            $payment->amount = $facts->amount;
            $payment->currency = $facts->currency;
            $payment->amountCzk = $facts->amountCzk;
            $payment->feeCzk = $facts->feeCzk;
            $payment->taxCzk = $taxCzk;
            $payment->country = $facts->country ?? $payment->country;
            $payment->billingInterval = $interval;
            $payment->subscriptionRef = $subscriptionRef;
            $payment->chargeRef = $facts->chargeRef ?? $payment->chargeRef;
            $payment->player = $player ?? $payment->player;
        }
    }

    private function kind(RevenuePaymentFacts $facts, null|RevenuePayment $existing): RevenuePaymentKind
    {
        if ($facts->source === RevenueSource::Stripe) {
            if ($facts->kind === RevenuePaymentKind::Other && $facts->paymentIntentId !== null && $this->voucherPurchaseRepository->findByPaymentIntentId($facts->paymentIntentId) !== null) {
                return RevenuePaymentKind::Voucher;
            }

            return $facts->kind;
        }

        if ($facts->kind->isMoneyBack()) {
            return $facts->kind;
        }

        // A store payment: the first of its subscription is a new one - decided once, kept on later syncs
        if ($existing !== null) {
            return $existing->kind;
        }

        return $facts->subscriptionRef !== null && $this->paymentRepository->subscriptionHasPayment($facts->subscriptionRef)
            ? RevenuePaymentKind::Renewal
            : RevenuePaymentKind::New;
    }

    private function stripeInterval(RevenuePaymentFacts $facts, null|string $subscriptionRef): null|string
    {
        if ($facts->source !== RevenueSource::Stripe || $subscriptionRef === null) {
            return null;
        }

        return $this->subscriptionRecordRepository->findByStripeSubscriptionId($subscriptionRef)?->billingInterval;
    }

    private function player(RevenuePaymentFacts $facts): null|Player
    {
        if ($facts->playerId !== null) {
            try {
                return $this->playerRepository->get($facts->playerId);
            } catch (PlayerNotFound) {
                return null;
            }
        }

        return $facts->stripeCustomerId !== null ? $this->playerRepository->findByStripeCustomerId($facts->stripeCustomerId) : null;
    }
}
