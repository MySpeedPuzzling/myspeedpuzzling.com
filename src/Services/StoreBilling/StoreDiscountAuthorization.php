<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling;

use DateInterval;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\StoreSubscription;
use SpeedPuzzling\Web\Entity\VoucherClaim;
use SpeedPuzzling\Web\Repository\StoreSubscriptionRepository;
use SpeedPuzzling\Web\Repository\VoucherClaimRepository;
use SpeedPuzzling\Web\Value\StoreSubscriptionConflict;

/**
 * The only gate of discounted in-app memberships (docs/features/mobile-apps/in-app-discounts.md "Security"). The ids of
 * the discounted store products are public and a modified app can buy any of them, so the purchase itself proves
 * nothing: it gives membership only while it is tied to a voucher claim of its own player with exactly its percentage.
 * StoreSubscription::grantsAccess() asks for that claim, so no path (renewal, restore, a chain moved to another account,
 * an admin's assignment, a writer handover) gets around it.
 *
 * The claim stays on the row for life - renewals and a resubscribe of the same player keep the price they were promised,
 * as a Stripe coupon with `duration: forever` does.
 */
readonly class StoreDiscountAuthorization
{
    /**
     * A purchase made while the voucher was valid may complete later (Ask to Buy waits for a parent up to a day, a
     * store notification may be late)
     */
    private const string EXPIRY_TOLERANCE = 'P7D';

    public function __construct(
        private StoreSubscriptionRepository $storeSubscriptionRepository,
        private VoucherClaimRepository $voucherClaimRepository,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Ties a discounted subscription to the voucher claim that allows it, or flags it. Runs on every sync, after the row
     * has its player: a refused row is allowed later when the player does claim the voucher.
     */
    public function authorize(StoreSubscription $subscription, Player $player, DateTimeImmutable $now): void
    {
        if ($subscription->isDiscountAllowed() === false) {
            $subscription->allowDiscount($this->claimFor($subscription, $player, $now));
        }

        if ($subscription->isDiscountAllowed()) {
            if ($subscription->conflict === StoreSubscriptionConflict::DiscountNotAllowed) {
                $subscription->flagConflict(null);
            }

            return;
        }

        if ($subscription->state->isAliveSource() === false || $subscription->conflict === StoreSubscriptionConflict::DiscountNotAllowed) {
            return;
        }

        $subscription->flagConflict(StoreSubscriptionConflict::DiscountNotAllowed);
        $this->logger->warning('A discounted in-app subscription was bought without a voucher of that discount - no membership given', [
            'store' => $subscription->store->value,
            'store_subscription_id' => $subscription->id->toString(),
            'player_id' => $player->id->toString(),
            'product_id' => $subscription->productId,
            'base_plan_id' => $subscription->basePlanId,
            'discount_percent' => $subscription->discountPercent,
        ]);
    }

    /**
     * The voucher is used up once its subscription writes the membership: no second discount on the web or in the other
     * store from the same claim.
     */
    public function spend(StoreSubscription $subscription, Player $player, DateTimeImmutable $now): void
    {
        $claim = $subscription->discountClaim;

        if ($claim === null) {
            return;
        }

        if ($claim->appliedAt === null) {
            $claim->markAsApplied($now);
        }

        if ($player->claimedDiscountVoucher !== null && $player->claimedDiscountVoucher->id->equals($claim->voucher->id)) {
            $player->clearClaimedDiscountVoucher();
        }
    }

    private function claimFor(StoreSubscription $subscription, Player $player, DateTimeImmutable $now): null|VoucherClaim
    {
        $percent = $subscription->discountPercent;

        if ($percent === null) {
            return null;
        }

        // The same player again: Google gives a resubscribe a new purchase token, a monthly ↔ yearly change a new chain
        $earlier = $this->storeSubscriptionRepository->findDiscountClaimOfPlayer($player->id->toString(), $percent);

        if ($earlier !== null && $earlier->voucher->isRevoked() === false) {
            return $earlier;
        }

        $voucher = $player->claimedDiscountVoucher;

        if (
            $voucher === null
            || $voucher->isPercentageDiscount() === false
            || $voucher->percentageDiscount !== $percent
            || $voucher->isRevoked()
            || $now > $voucher->validUntil->add(new DateInterval(self::EXPIRY_TOLERANCE))
        ) {
            return null;
        }

        return $this->voucherClaimRepository->findByPlayerAndVoucher($player->id->toString(), $voucher->id->toString());
    }
}
