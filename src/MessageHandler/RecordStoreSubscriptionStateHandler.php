<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\StoreSubscription;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RecordStoreSubscriptionState;
use SpeedPuzzling\Web\Repository\MembershipRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StoreSubscriptionRepository;
use SpeedPuzzling\Web\Services\StoreBilling\MembershipBillingWriter;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings;
use SpeedPuzzling\Web\Services\StoreBilling\StoreDiscountAuthorization;
use SpeedPuzzling\Web\Value\StoreAccountToken;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreRecordResult;
use SpeedPuzzling\Web\Value\StoreRecordStatus;
use SpeedPuzzling\Web\Value\StoreSnapshot;
use SpeedPuzzling\Web\Value\StoreSubscriptionConflict;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Records a store subscription's fresh state (H §12.4 - §12.6): ledger upsert, mapping to a player, writer decision,
 * projection. Serialized per subscription by the message lock, and per player by the membership row's lock that every
 * writer of the subscription columns takes first (Stripe handlers included).
 *
 * Mapping (H §12.5): an existing row keeps its player - unless the store's fresh answer carries the account token of
 * ANOTHER living player (review B1: an Apple chain keeps its `originalTransactionId` for life, so a resubscribe after a
 * lapse - from a second MySpeedPuzzling account on the same Apple Account, or from the new account of somebody who
 * deleted the old one - comes back on the same row): then the row moves to that player for the new period, the
 * previous owner's membership from this row ends and the move is kept in `owner_history`. An admin can move a row the
 * same way ("Assign to player"). A Google token that replaced another inherits that one's player; a new row goes by the
 * account token the store echoed; a purchase without a token goes to the signed-in player who attached it from the
 * app; nothing matching = `unknown_account` (Google then refunds it by itself - not acknowledged). A row of a deleted
 * account whose token maps to nobody stays detached (a warning when it is paid).
 */
#[AsMessageHandler]
readonly final class RecordStoreSubscriptionStateHandler
{
    public function __construct(
        private StoreSubscriptionRepository $storeSubscriptionRepository,
        private MembershipRepository $membershipRepository,
        private PlayerRepository $playerRepository,
        private MembershipBillingWriter $billingWriter,
        private StoreBillingSettings $settings,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private StoreDiscountAuthorization $discountAuthorization,
    ) {
    }

    public function __invoke(RecordStoreSubscriptionState $message): StoreRecordResult
    {
        $snapshot = $message->snapshot;
        $now = $this->clock->now();
        $claimer = $this->claimingPlayer($message->claimingPlayerId);

        $existing = $this->storeSubscriptionRepository->findByStoreKey($snapshot->store, $snapshot->storeKey);
        $linked = $snapshot->linkedStoreKey !== null && $snapshot->linkedStoreKey !== $snapshot->storeKey
            ? $this->storeSubscriptionRepository->findByStoreKey($snapshot->store, $snapshot->linkedStoreKey)
            : null;

        // A move to another owner (review B1) was committed before this record (MoveStoreSubscriptionToNewOwner)
        if ($existing !== null && $existing->isDetachedFromDeletedPlayer()) {
            return $this->recordDetached($existing, $message, $claimer !== null);
        }

        $player = $existing->player ?? $this->mapNewPurchase($snapshot, $claimer, $linked);

        // The membership row's lock before anything is written: a Stripe handler of the same player waits for this
        // transaction - and we for theirs (H §12.4)
        $membership = $player !== null ? $this->membershipRepository->findByPlayerIdForUpdate($player->id->toString()) : null;

        // Read again under the lock - a Stripe handler may have moved the writer meanwhile
        $subscription = $this->storeSubscriptionRepository->findByStoreKey($snapshot->store, $snapshot->storeKey);

        $wasRunning = $subscription?->isRunningForItsPlayer() === true || $linked?->isRunningForItsPlayer() === true;

        if ($subscription === null) {
            $subscription = new StoreSubscription(Uuid::uuid7(), $snapshot->store, $snapshot->storeKey, $now, $snapshot);
            $this->storeSubscriptionRepository->save($subscription);
        }

        $subscription->applySnapshot($snapshot, $now, $message->revokedAt);
        $subscription->rememberEventSignedAt($message->eventSignedAt);

        if ($player === null) {
            $this->replaceLinked($linked, $subscription, $now);
            $subscription->flagConflict(StoreSubscriptionConflict::UnknownAccount);
            $this->logger->info('Store subscription matches no player', [
                'store' => $snapshot->store->value,
                'store_subscription_id' => $subscription->id->toString(),
                'environment' => $snapshot->environment->value,
            ]);

            return $this->result(StoreRecordStatus::UnknownAccount, $subscription, $snapshot, null);
        }

        if ($subscription->player === null) {
            $subscription->belongsTo($player);
        }

        // Before anything is granted: a discounted product needs the player's own voucher of that discount
        $this->discountAuthorization->authorize($subscription, $player, $now);
        $this->replaceLinked($linked, $subscription, $now);

        if ($subscription->sharedOwnership) {
            $this->logger->warning('Store subscription owned through Family Sharing or a group - never projected', [
                'store_subscription_id' => $subscription->id->toString(),
                'player_id' => $player->id->toString(),
            ]);
        }

        [$status, $handOverToStripe] = $this->billingWriter->recordStoreSubscription(
            $subscription,
            $player,
            $membership,
            $message->stripeRunning,
            $now,
        );

        if ($subscription->isDiscountAllowed() === false && $subscription->state->isAliveSource()) {
            $status = StoreRecordStatus::DiscountNotAllowed;
        }

        // Acknowledge / refund follow the writer's decision - a later claimer override must not turn a purchase that
        // doubles a living Stripe subscription into an acknowledged one (review N1)
        $writerStatus = $status;

        if ($claimer !== null && $claimer->id->equals($player->id) === false) {
            // Somebody else's purchase posted from this account's app - recorded for its owner, refused to the claimer
            if ($subscription->conflict === null) {
                $subscription->flagConflict(StoreSubscriptionConflict::OtherAccount);
            }

            $this->logger->info('Store subscription attached by another account was refused', [
                'store' => $snapshot->store->value,
                'store_subscription_id' => $subscription->id->toString(),
                'player_id' => $player->id->toString(),
                'claiming_player_id' => $claimer->id->toString(),
            ]);

            $status = StoreRecordStatus::OtherAccount;
        }

        $membershipStarted = $wasRunning === false
            && $subscription->isRunningForItsPlayer()
            && $status === StoreRecordStatus::Active
            && $snapshot->environment === StoreEnvironment::Production;

        return $this->result($status, $subscription, $snapshot, $player, $handOverToStripe, $writerStatus, $message->assignToPlayerId !== null, $membershipStarted);
    }

    /**
     * A refused discounted purchase replaces nothing: it gives no membership, so the subscription before it must not lose
     * the period it still has.
     */
    private function replaceLinked(null|StoreSubscription $linked, StoreSubscription $subscription, DateTimeImmutable $now): void
    {
        if ($linked !== null && $subscription->isDiscountAllowed()) {
            $linked->replacedBy($subscription, $now);
        }
    }

    private function claimingPlayer(null|string $playerId): null|Player
    {
        if ($playerId === null) {
            return null;
        }

        try {
            return $this->playerRepository->get($playerId);
        } catch (PlayerNotFound) {
            return null;
        }
    }

    /**
     * @see H §12.5 rules 2-4
     */
    private function mapNewPurchase(StoreSnapshot $snapshot, null|Player $claimer, null|StoreSubscription $linked): null|Player
    {
        if ($linked?->player !== null) {
            return $linked->player;
        }

        $tokens = array_values(array_filter([$snapshot->accountToken, ...$snapshot->expiredAccountTokens], 'is_string'));

        foreach ($tokens as $token) {
            $player = $this->playerRepository->findByStoreAccountToken($token);

            if ($player !== null) {
                return $player;
            }
        }

        if ($claimer === null) {
            return null;
        }

        if ($snapshot->accountToken === null) {
            // A purchase made outside the app (offer code, App Store) restored by the signed-in player (H §12.5 rule 4)
            return $claimer;
        }

        // The claimer's own token, not stored yet (the paywall stores it first - a defensive fallback)
        if (Uuid::isValid($snapshot->accountToken) && StoreAccountToken::forPlayer($claimer->id)->equals(Uuid::fromString($snapshot->accountToken))) {
            $claimer->ensureStoreAccountToken();

            return $claimer;
        }

        return null;
    }

    private function recordDetached(StoreSubscription $subscription, RecordStoreSubscriptionState $message, bool $claimed): StoreRecordResult
    {
        $subscription->applySnapshot($message->snapshot, $this->clock->now(), $message->revokedAt);
        $subscription->rememberEventSignedAt($message->eventSignedAt);

        if ($subscription->state->grantsAccess()) {
            // Somebody pays for a chain whose account was deleted, with a token we cannot map (review B1) - support
            // assigns it on the admin page
            $this->logger->warning('A paid store subscription of a deleted account carries no known account token - assign it on /admin/store-subscriptions', [
                'store' => $subscription->store->value,
                'store_subscription_id' => $subscription->id->toString(),
            ]);
        }

        $this->logger->info('Store subscription of a deleted account', [
            'store' => $subscription->store->value,
            'store_subscription_id' => $subscription->id->toString(),
            'claimed' => $claimed,
        ]);

        return $this->result(
            $claimed ? StoreRecordStatus::OtherAccount : StoreRecordStatus::DeletedPlayer,
            $subscription,
            $message->snapshot,
            null,
        );
    }

    private function result(
        StoreRecordStatus $status,
        StoreSubscription $subscription,
        StoreSnapshot $snapshot,
        null|Player $player,
        null|string $handOverToStripe = null,
        null|StoreRecordStatus $writerStatus = null,
        bool $assignedByAdmin = false,
        bool $membershipStarted = false,
    ): StoreRecordResult {
        $isGoogle = $subscription->store === StoreKind::GooglePlay;
        $writerStatus ??= $status;
        $owned = $player !== null && $status !== StoreRecordStatus::OtherAccount;
        $accepted = $subscription->isAcceptedEnvironment($this->settings->acceptSandbox);

        // H §12.6: the server acknowledges a purchase it delivers - never one it cannot map, refuses, or that doubles
        // a living paid source (unacknowledged, Google refunds it after 3 days)
        $shouldAcknowledge = $isGoogle
            && $snapshot->acknowledged === false
            && $player !== null
            && $accepted
            && $subscription->state->grantsAccess()
            && $writerStatus === StoreRecordStatus::Active;

        $shouldRevoke = $isGoogle
            && ($writerStatus === StoreRecordStatus::StripeAlive
                // An admin who moves a discounted chain to a player without the voucher decides about its money separately
                || ($writerStatus === StoreRecordStatus::DiscountNotAllowed && $assignedByAdmin === false))
            && $subscription->state->isAliveSource()
            && $subscription->revokedAt === null;

        return new StoreRecordResult(
            status: $status,
            storeSubscriptionId: $subscription->id->toString(),
            playerId: $owned ? $player->id->toString() : null,
            accountToken: $subscription->accountToken?->toString(),
            playerAccountToken: $owned ? $player->ensureStoreAccountToken()->toString() : null,
            handOverToStripeSubscriptionId: $handOverToStripe,
            shouldAcknowledge: $shouldAcknowledge,
            shouldRevokeAndRefund: $shouldRevoke,
            assignedByAdmin: $assignedByAdmin && $owned,
            membershipStarted: $membershipStarted && $owned,
        );
    }
}
