<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Message\AttributeReferral;
use SpeedPuzzling\Web\Message\MoveStoreSubscriptionToNewOwner;
use SpeedPuzzling\Web\Message\RecordStoreSubscriptionState;
use SpeedPuzzling\Web\Message\SyncRevenue;
use SpeedPuzzling\Web\Message\SyncStoreSubscription;
use SpeedPuzzling\Web\Message\UpdateMembershipSubscription;
use SpeedPuzzling\Web\Query\GetStoreBillingCandidate;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingGateways;
use SpeedPuzzling\Web\Services\StoreBilling\StripeSubscriptionLiveness;
use SpeedPuzzling\Web\Value\StoreRecordResult;
use SpeedPuzzling\Web\Value\StoreSnapshot;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A notification is only a trigger - the state always comes from a fresh read of the store API (H §11): read (outside
 * any transaction, SyncStoreSubscription is HandledOutsideTransaction), ask Stripe whether the player's subscription
 * still runs when that decides anything (fails closed), record (RecordStoreSubscriptionState, its own transaction),
 * then the store calls that must follow a committed record (Google acknowledge / revoke, Apple Set App Account Token)
 * and, when the writer moved back to Stripe, Stripe's own re-projection.
 *
 * @throws StoreApiUnavailable the store or Stripe did not answer - nothing was written, the caller retries
 */
#[AsMessageHandler]
readonly final class SyncStoreSubscriptionHandler
{
    public function __construct(
        private StoreBillingGateways $gateways,
        private GetStoreBillingCandidate $getStoreBillingCandidate,
        private StripeSubscriptionLiveness $stripeSubscriptionLiveness,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SyncStoreSubscription $message): StoreRecordResult
    {
        $gateway = $this->gateways->for($message->store);
        $snapshot = $gateway->read($message->storeKey, $message->environmentHint);

        // Review B1: a chain another living player pays for now (or an admin assigns) moves first, in its own
        // transaction - the previous owner's membership lets go of it before the new owner's takes it
        $this->messageBus->dispatch(new MoveStoreSubscriptionToNewOwner($snapshot, $message->assignToPlayerId));

        $envelope = $this->messageBus->dispatch(new RecordStoreSubscriptionState(
            snapshot: $snapshot,
            claimingPlayerId: $message->claimingPlayerId,
            stripeRunning: $this->stripeRunning($snapshot, $message->claimingPlayerId),
            revokedAt: $message->revokedAt,
            eventSignedAt: $message->eventSignedAt,
            assignToPlayerId: $message->assignToPlayerId,
        ));

        $result = $envelope->last(HandledStamp::class)?->getResult();
        assert($result instanceof StoreRecordResult);

        if ($result->handOverToStripeSubscriptionId !== null) {
            try {
                $this->messageBus->dispatch(new UpdateMembershipSubscription($result->handOverToStripeSubscriptionId));
            } catch (\Throwable $e) {
                // The store's part is committed; Stripe's own webhooks re-project the subscription later anyway
                $this->logger->warning('Could not hand the membership back to Stripe after the store subscription ended', [
                    'stripe_subscription_id' => $result->handOverToStripeSubscriptionId,
                    'store_subscription_id' => $result->storeSubscriptionId,
                    'exception' => $e,
                ]);
            }
        }

        $gateway->afterRecord($snapshot, $result);

        // Before the revenue sync below, which books the affiliate's share of what this player pays
        if ($result->membershipStarted && $result->playerId !== null) {
            try {
                $this->messageBus->dispatch(new AttributeReferral($result->playerId));
            } catch (\Throwable $e) {
                $this->logger->warning('The referral of a new store subscriber could not be recorded', [
                    'player_id' => $result->playerId,
                    'exception' => $e,
                ]);
            }
        }

        // The revenue dashboard follows (docs/features/revenue.md "Sync") - queued, never in the way of the billing
        try {
            $this->messageBus->dispatch(SyncRevenue::afterStoreSync());
        } catch (\Throwable $e) {
            $this->logger->info('The revenue sync could not be queued - the cron catches up', [
                'exception' => $e,
            ]);
        }

        return $result;
    }

    /**
     * @throws StoreApiUnavailable
     */
    private function stripeRunning(StoreSnapshot $snapshot, null|string $claimingPlayerId): bool
    {
        $stripeSubscriptionId = $this->getStoreBillingCandidate->stripeSubscriptionId(
            $snapshot->store->value,
            $snapshot->storeKey,
            $snapshot->linkedStoreKey,
            array_values(array_filter([$snapshot->accountToken, ...$snapshot->expiredAccountTokens], 'is_string')),
            $claimingPlayerId,
        );

        if ($stripeSubscriptionId === null) {
            return false;
        }

        return $this->stripeSubscriptionLiveness->isRunning($stripeSubscriptionId);
    }
}
