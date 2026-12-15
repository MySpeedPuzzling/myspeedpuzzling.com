<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling;

use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Membership;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\StoreSubscription;
use SpeedPuzzling\Web\Repository\MembershipRepository;
use SpeedPuzzling\Web\Repository\StoreSubscriptionRepository;
use SpeedPuzzling\Web\Value\StoreProjection;
use SpeedPuzzling\Web\Value\StoreRecordStatus;
use SpeedPuzzling\Web\Value\StoreSubscriptionConflict;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;

/**
 * One writer per membership row (docs/features/mobile-apps/research/H-billing-verification.md §10.4, §13.2): Stripe, or
 * one in-app store chain - never both. Decides who writes the subscription columns and hands the role over when the
 * writer ended and another source of the player is alive, so a player is never paying while having no access.
 *
 * Every caller holds the membership row's lock (MembershipRepository::findByPlayerIdForUpdate() / lockForUpdate()), so
 * a Stripe handler and a store record of the same player never decide at the same time.
 */
readonly class MembershipBillingWriter
{
    public function __construct(
        private StoreSubscriptionRepository $storeSubscriptionRepository,
        private MembershipRepository $membershipRepository,
        private StoreBillingSettings $settings,
        private LoggerInterface $logger,
        private StoreDiscountAuthorization $discountAuthorization,
    ) {
    }

    /**
     * After a store subscription's fresh state was applied to its ledger row (RecordStoreSubscriptionStateHandler).
     *
     * @param bool $stripeRunning Stripe said the player's subscription runs or retries (asked before the record,
     *     outside the transaction - StripeSubscriptionLiveness); the membership's own columns are checked here too
     * @return array{0: StoreRecordStatus, 1: null|string} the status, and the Stripe subscription to re-project when
     *     the writer just moved back to Stripe
     */
    public function recordStoreSubscription(
        StoreSubscription $subscription,
        Player $player,
        null|Membership $membership,
        bool $stripeRunning,
        DateTimeImmutable $now,
    ): array {
        $acceptSandbox = $this->settings->acceptSandbox;
        $grantsAccess = $subscription->grantsAccess($acceptSandbox);

        if ($membership === null) {
            // A purchase that never had access (pending, a refused sandbox one) creates no membership row - and so
            // uses up no free-trial eligibility (H §11.2)
            if ($grantsAccess === false) {
                return [$this->inactiveStatus($subscription), null];
            }

            $this->warnAboutRefusedTrial($subscription, $player, hadMembership: false);
            $membership = new Membership(Uuid::uuid7(), $player, $now);
            $membership->becomeStoreBilled($subscription, StoreProjection::of($subscription, $acceptSandbox), $now);
            $this->membershipRepository->save($membership);
            $this->discountAuthorization->spend($subscription, $player, $now);

            return [StoreRecordStatus::Active, null];
        }

        $writer = $membership->storeSubscription;

        if ($writer !== null && $writer->id->equals($subscription->id)) {
            $membership->projectStoreSubscription(StoreProjection::of($subscription, $acceptSandbox), $now);

            if ($grantsAccess) {
                return [StoreRecordStatus::Active, null];
            }

            if ($subscription->state->isEnded() || $subscription->isAcceptedEnvironment($acceptSandbox) === false) {
                if ($this->handOverToAliveStoreSubscription($membership, $now, except: $subscription)) {
                    return [$this->inactiveStatus($subscription), null];
                }

                if ($membership->stripeSubscriptionId !== null && $stripeRunning) {
                    return [$this->inactiveStatus($subscription), $membership->stripeSubscriptionId];
                }
            }

            return [$this->inactiveStatus($subscription), null];
        }

        if ($grantsAccess === false) {
            return [$this->inactiveStatus($subscription), null];
        }

        // A Google plan change / resubscribe: the newer token supersedes the writer and takes over in the same
        // transaction (H §11.2) - the chain goes on, it is no second paid source
        if ($writer !== null && $writer->replacedBy !== null && $writer->replacedBy->id->equals($subscription->id)) {
            $this->becomeWriter($membership, $subscription, $now);

            return [StoreRecordStatus::Active, null];
        }

        if ($writer !== null && $writer->isAliveSource($acceptSandbox)) {
            if ($subscription->conflict !== StoreSubscriptionConflict::OtherStoreAlive) {
                $subscription->flagConflict(StoreSubscriptionConflict::OtherStoreAlive);
                $this->logger->warning('Two paid sources: an in-app subscription was bought while another store subscription is alive', [
                    'player_id' => $player->id->toString(),
                    'store_subscription_id' => $subscription->id->toString(),
                    'writer_store_subscription_id' => $writer->id->toString(),
                ]);
            }

            return [StoreRecordStatus::OtherStoreAlive, null];
        }

        if ($membership->hasRunningStripeSubscription($now) || ($membership->stripeSubscriptionId !== null && $stripeRunning)) {
            if ($subscription->conflict !== StoreSubscriptionConflict::StripeAlive) {
                $subscription->flagConflict(StoreSubscriptionConflict::StripeAlive);
                $this->logger->warning('Two paid sources: an in-app subscription was bought while the Stripe subscription is alive', [
                    'player_id' => $player->id->toString(),
                    'store' => $subscription->store->value,
                    'store_subscription_id' => $subscription->id->toString(),
                    'stripe_subscription_id' => $membership->stripeSubscriptionId,
                ]);
            }

            return [StoreRecordStatus::StripeAlive, null];
        }

        // Nobody alive writes: this subscription takes over (a first purchase next to a trial or voucher days, a
        // purchase after Stripe or another store chain ended)
        $this->warnAboutRefusedTrial($subscription, $player, hadMembership: true);
        $this->becomeWriter($membership, $subscription, $now);

        return [StoreRecordStatus::Active, null];
    }

    /**
     * After a Stripe handler wrote the columns (UpdateMembershipSubscription, CancelMembershipSubscription,
     * TerminateMembershipDueToDispute): when the Stripe subscription ended for good and a store subscription of the
     * player is alive - bought next to the living Stripe one (`stripe_alive`) - the store chain takes over at once.
     * `$stripeEnded` = a terminal Stripe status (canceled, incomplete_expired, unpaid), never past_due.
     * A strict no-op for a player without store subscriptions.
     */
    public function afterStripeWrite(Membership $membership, bool $stripeEnded, DateTimeImmutable $now): void
    {
        // Ended = a terminal Stripe status, even while cancel() left days of the paid period in `ends_at`: the store
        // subscription the player pays meanwhile covers them, and nothing else would wake the handover at that moment
        if ($membership->storeSubscription !== null || $stripeEnded === false) {
            return;
        }

        if ($this->handOverToAliveStoreSubscription($membership, $now, except: null)) {
            $this->logger->info('The Stripe subscription ended - an in-app store subscription took over the membership', [
                'membership_id' => $membership->id->toString(),
                'stripe_subscription_id' => $membership->stripeSubscriptionId,
            ]);
        }
    }

    /**
     * The chain moved to another player (review B1, RecordStoreSubscriptionStateHandler): the previous owner's
     * membership no longer has it as its writer - access from it ends now at the latest (an earlier end stays), and
     * another living store subscription of theirs takes over. No e-mail: the subscription goes on, for somebody else.
     */
    public function releaseMovedSubscription(Membership $membership, StoreSubscription $subscription, DateTimeImmutable $now): void
    {
        if ($membership->storeSubscription === null || $membership->storeSubscription->id->equals($subscription->id) === false) {
            return;
        }

        $membership->endStoreBillingNow($now);
        $this->handOverToAliveStoreSubscription($membership, $now, except: $subscription);
    }

    private function handOverToAliveStoreSubscription(Membership $membership, DateTimeImmutable $now, null|StoreSubscription $except): bool
    {
        $acceptSandbox = $this->settings->acceptSandbox;

        foreach ($this->storeSubscriptionRepository->findAliveOfPlayer($membership->player->id->toString()) as $candidate) {
            if ($except !== null && $candidate->id->equals($except->id)) {
                continue;
            }

            if ($candidate->isAliveSource($acceptSandbox) === false) {
                continue;
            }

            $this->becomeWriter($membership, $candidate, $now);

            return true;
        }

        return false;
    }

    private function becomeWriter(Membership $membership, StoreSubscription $subscription, DateTimeImmutable $now): void
    {
        if (
            $subscription->conflict === StoreSubscriptionConflict::StripeAlive
            || $subscription->conflict === StoreSubscriptionConflict::OtherStoreAlive
        ) {
            $subscription->flagConflict(null);
        }

        $membership->becomeStoreBilled($subscription, StoreProjection::of($subscription, $this->settings->acceptSandbox), $now);
        $this->discountAuthorization->spend($subscription, $membership->player, $now);
    }

    /**
     * Review S7: a store trial our one rule did not allow - the player had a membership before, or the trial is switched
     * off - got access anyway (Apple ignoring `allowIntroductoryOffer: false`, a replayed eligibility JWS, a hand-made
     * Google offer token). A week of membership is the whole damage: detection, not prevention. Once per row - at its
     * first access.
     */
    private function warnAboutRefusedTrial(StoreSubscription $subscription, Player $player, bool $hadMembership): void
    {
        if ($subscription->offerPhase !== 'free_trial' || $subscription->accessGrantedAt === null) {
            return;
        }

        if ($hadMembership === false && $this->settings->offerTrial) {
            return;
        }

        $this->logger->warning('A store free trial our trial rule did not allow got access', [
            'store' => $subscription->store->value,
            'store_subscription_id' => $subscription->id->toString(),
            'player_id' => $player->id->toString(),
            'had_membership' => $hadMembership,
            'trial_switched_on' => $this->settings->offerTrial,
        ]);
    }

    private function inactiveStatus(StoreSubscription $subscription): StoreRecordStatus
    {
        return $subscription->state === StoreSubscriptionState::Pending ? StoreRecordStatus::Pending : StoreRecordStatus::Inactive;
    }
}
