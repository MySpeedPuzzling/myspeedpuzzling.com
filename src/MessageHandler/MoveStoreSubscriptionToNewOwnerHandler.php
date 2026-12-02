<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\StoreSubscription;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\MoveStoreSubscriptionToNewOwner;
use SpeedPuzzling\Web\Repository\MembershipRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StoreSubscriptionRepository;
use SpeedPuzzling\Web\Services\StoreBilling\MembershipBillingWriter;
use SpeedPuzzling\Web\Value\StoreSnapshot;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Review B1. An Apple chain keeps its `originalTransactionId` for life (renewals, plan changes, a resubscribe after a
 * lapse), so a resubscribe from a second MySpeedPuzzling account on the same Apple Account - or from the new account of
 * somebody who deleted the old one - comes back on the same ledger row. The store's fresh answer names who pays now
 * (the latest transaction's `appAccountToken`): when that is another living player, the row moves to them for the new
 * period. The same player resubscribing, a renewal, a purchase without a token or a token of nobody leave the row as
 * it is. Google: every purchase has its own token, so only an admin moves a Google row.
 */
#[AsMessageHandler]
readonly final class MoveStoreSubscriptionToNewOwnerHandler
{
    public function __construct(
        private StoreSubscriptionRepository $storeSubscriptionRepository,
        private MembershipRepository $membershipRepository,
        private PlayerRepository $playerRepository,
        private MembershipBillingWriter $billingWriter,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(MoveStoreSubscriptionToNewOwner $message): bool
    {
        $snapshot = $message->snapshot;
        $subscription = $this->storeSubscriptionRepository->findByStoreKey($snapshot->store, $snapshot->storeKey);

        if ($subscription === null) {
            return false;
        }

        $newOwner = $this->newOwnerOf($subscription, $snapshot, $message->assignToPlayerId);

        if ($newOwner === null) {
            return false;
        }

        $now = $this->clock->now();
        $previous = $subscription->player;

        if ($previous !== null) {
            // The previous owner's membership row lock first - the same order every writer of it takes (H §12.4)
            $previousMembership = $this->membershipRepository->findByPlayerIdForUpdate($previous->id->toString());

            if ($previousMembership !== null) {
                $this->billingWriter->releaseMovedSubscription($previousMembership, $subscription, $now);
            }
        }

        $reason = $message->assignToPlayerId !== null ? 'admin' : 'resubscribed_with_another_account';
        $subscription->moveTo($newOwner, $reason, $now);

        $this->logger->info('A store subscription moved to another player', [
            'store' => $subscription->store->value,
            'store_subscription_id' => $subscription->id->toString(),
            'from_player_id' => $previous?->id->toString(),
            'to_player_id' => $newOwner->id->toString(),
            'reason' => $reason,
        ]);

        return true;
    }

    private function newOwnerOf(StoreSubscription $subscription, StoreSnapshot $snapshot, null|string $assignToPlayerId): null|Player
    {
        if ($assignToPlayerId !== null) {
            try {
                $assignee = $this->playerRepository->get($assignToPlayerId);
            } catch (PlayerNotFound) {
                return null;
            }

            return $subscription->player === null || $subscription->player->id->equals($assignee->id) === false ? $assignee : null;
        }

        if ($snapshot->accountToken === null || $snapshot->ownedByAnotherAccount) {
            return null;
        }

        $tokenPlayer = $this->playerRepository->findByStoreAccountToken($snapshot->accountToken);

        if ($tokenPlayer === null) {
            return null;
        }

        return $subscription->player === null || $subscription->player->id->equals($tokenPlayer->id) === false ? $tokenPlayer : null;
    }
}
