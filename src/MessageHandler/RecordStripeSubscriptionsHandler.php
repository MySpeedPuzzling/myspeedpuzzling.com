<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\StripeSubscriptionRecord;
use SpeedPuzzling\Web\Message\RecordStripeSubscriptions;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StripeSubscriptionRecordRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Overwrites the copy with what Stripe says now - Stripe is the truth, the record only keeps the dashboard fast
 */
#[AsMessageHandler]
readonly final class RecordStripeSubscriptionsHandler
{
    public function __construct(
        private StripeSubscriptionRecordRepository $recordRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordStripeSubscriptions $message): void
    {
        $now = $this->clock->now();

        foreach ($message->subscriptions as $facts) {
            $player = $facts->customerId !== '' ? $this->playerRepository->findByStripeCustomerId($facts->customerId) : null;
            $record = $this->recordRepository->findByStripeSubscriptionId($facts->subscriptionId);

            if ($record === null) {
                $this->recordRepository->save(new StripeSubscriptionRecord(
                    id: Uuid::uuid7(),
                    stripeSubscriptionId: $facts->subscriptionId,
                    stripeCustomerId: $facts->customerId,
                    player: $player,
                    status: $facts->status,
                    priceLookupKey: $facts->priceLookupKey,
                    billingInterval: $facts->billingInterval,
                    unitAmount: $facts->unitAmount,
                    currency: $facts->currency,
                    discountPercent: $facts->discountPercent,
                    startedAt: $facts->startedAt,
                    trialEndsAt: $facts->trialEndsAt,
                    cancelling: $facts->cancelling,
                    canceledAt: $facts->canceledAt,
                    endedAt: $facts->endedAt,
                    syncedAt: $now,
                ));
                continue;
            }

            $record->stripeCustomerId = $facts->customerId;
            $record->player = $player ?? $record->player;
            $record->status = $facts->status;
            $record->priceLookupKey = $facts->priceLookupKey;
            $record->billingInterval = $facts->billingInterval;
            $record->unitAmount = $facts->unitAmount;
            $record->currency = $facts->currency;
            $record->discountPercent = $facts->discountPercent;
            $record->startedAt = $facts->startedAt;
            $record->trialEndsAt = $facts->trialEndsAt;
            $record->cancelling = $facts->cancelling;
            $record->canceledAt = $facts->canceledAt;
            $record->endedAt = $facts->endedAt;
            $record->syncedAt = $now;
        }
    }
}
