<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\MembershipNotFound;
use SpeedPuzzling\Web\Message\CancelMembershipSubscription;
use SpeedPuzzling\Web\Repository\MembershipRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\StoreBilling\MembershipBillingWriter;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Serialized per subscription by the message lock (CancelMembershipSubscription is SerializedByLock), and per player by
 * the membership row's lock that every writer of the subscription columns takes (H §12.4). While an in-app store
 * subscription writes the columns, they are left alone (H §13.1).
 */
#[AsMessageHandler]
readonly final class CancelMembershipSubscriptionHandler
{
    public function __construct(
        private MembershipRepository $membershipRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private MembershipBillingWriter $billingWriter,
    ) {
    }

    public function __invoke(CancelMembershipSubscription $message): void
    {
        try {
            $membership = $this->membershipRepository->getByStripeSubscriptionId($message->stripeSubscriptionId);
        } catch (MembershipNotFound) {
            $this->logger->info('Subscription deletion webhook received for non-existent membership', [
                'subscription_id' => $message->stripeSubscriptionId,
            ]);

            return;
        }

        $this->membershipRepository->lockForUpdate($membership);

        // Validate that this subscription is the current one for this membership
        if ($membership->stripeSubscriptionId !== $message->stripeSubscriptionId) {
            $this->logger->warning('Subscription deletion webhook received for membership with different subscription', [
                'webhook_subscription_id' => $message->stripeSubscriptionId,
                'current_subscription_id' => $membership->stripeSubscriptionId,
                'membership_id' => $membership->id->toString(),
            ]);

            return;
        }

        // Read before cancel() - the billing writer may rewrite the subscription columns
        $endedSubscriptionCouponId = $membership->stripeDiscountCouponId;

        if ($membership->storeSubscription !== null) {
            $this->logger->info('Stripe subscription deletion left the membership alone - an in-app store subscription writes it', [
                'subscription_id' => $message->stripeSubscriptionId,
                'store_subscription_id' => $membership->storeSubscription->id->toString(),
            ]);
        } else {
            $now = $this->clock->now();
            $membership->cancel($now);
            $this->billingWriter->afterStripeWrite($membership, stripeEnded: true, now: $now);
        }

        // The discount voucher this subscription used is spent with it, so a future subscription starts fresh.
        // A voucher claimed for the next subscription (entered while this one was ending, e.g. to switch to yearly)
        // never was on this subscription and stays.
        $player = $this->playerRepository->get($membership->player->id->toString());
        $claimedVoucher = $player->claimedDiscountVoucher;
        if (
            $claimedVoucher !== null
            && $claimedVoucher->stripeCouponId !== null
            && $claimedVoucher->stripeCouponId === $endedSubscriptionCouponId
        ) {
            $player->clearClaimedDiscountVoucher();

            $this->logger->info('Cleared claimed discount voucher on subscription cancellation', [
                'player_id' => $player->id->toString(),
                'subscription_id' => $message->stripeSubscriptionId,
            ]);
        }
    }
}
