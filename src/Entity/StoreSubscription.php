<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\MembershipPlan;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreSnapshot;
use SpeedPuzzling\Web\Value\StoreSubscriptionConflict;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;

/**
 * The ledger of in-app store subscriptions (docs/features/mobile-apps/research/H-billing-verification.md §10.2): one row
 * per Apple subscription chain (`originalTransactionId`) or per Google purchase token. It holds the store's last known
 * state - always from a fresh API read, never from a notification's contents - and survives the player's deletion
 * (`player` set to null by DeletePlayerHandler, the row kept for support and the store's later notifications).
 *
 * The membership row a store chain bills is written only through Membership::projectStoreSubscription(), and only while
 * this row is the membership's writer (`membership.store_subscription_id`, MembershipBillingWriter).
 */
#[Entity]
#[UniqueConstraint(name: 'store_subscription_store_key', columns: ['store', 'store_key'])]
#[Index(name: 'store_subscription_account_token', columns: ['account_token'])]
#[Index(name: 'store_subscription_expires_at', columns: ['expires_at'])]
class StoreSubscription
{
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $player = null;

    /** What the store echoed (Apple `appAccountToken`, Google `obfuscatedExternalAccountId`) - kept after deletion */
    #[Column(type: UuidType::NAME, nullable: true)]
    public null|UuidInterface $accountToken = null;

    #[Column(length: 16, enumType: StoreEnvironment::class)]
    public StoreEnvironment $environment;

    /** Google `linkedPurchaseToken`: the older token this purchase replaced (plan change, resubscribe) */
    #[Column(length: 1024, nullable: true)]
    public null|string $linkedStoreKey = null;

    /** Google: the row of the newer token that superseded this one */
    #[ManyToOne(targetEntity: self::class)]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|StoreSubscription $replacedBy = null;

    #[Column(length: 128)]
    public string $productId;

    #[Column(length: 64, nullable: true)]
    public null|string $basePlanId = null;

    /** The existing Stripe plan enum - its values are the Stripe lookup keys, so the column is wider than H's 16 */
    #[Column(length: 32, nullable: true, enumType: MembershipPlan::class)]
    public null|MembershipPlan $plan = null;

    #[Column(length: 24, enumType: StoreSubscriptionState::class)]
    public StoreSubscriptionState $state;

    #[Column]
    public bool $autoRenew = false;

    #[Column(nullable: true)]
    public null|DateTimeImmutable $expiresAt = null;

    #[Column(nullable: true)]
    public null|DateTimeImmutable $graceExpiresAt = null;

    /** The store's revocation date (Google: the first revocation notification's event time) - never moved later */
    #[Column(nullable: true)]
    public null|DateTimeImmutable $revokedAt = null;

    #[Column(length: 32, nullable: true)]
    public null|string $revocationReason = null;

    /** The first sync that saw the row without access - clamps `membership.ends_at` (H §11.2); cleared on access */
    #[Column(nullable: true)]
    public null|DateTimeImmutable $endedSeenAt = null;

    /** The first sync that saw the row with access - "this player had a store subscription" (not in H, see STATUS) */
    #[Column(nullable: true)]
    public null|DateTimeImmutable $accessGrantedAt = null;

    /** `free_trial` while a store introductory offer runs */
    #[Column(length: 24, nullable: true)]
    public null|string $offerPhase = null;

    #[Column(nullable: true)]
    public null|DateTimeImmutable $offerEndsAt = null;

    /**
     * When the chain's store free trial (intro offer) started - set by the first sync that sees `offerPhase` free_trial,
     * never cleared. `offerPhase` is only the current state: once the trial turns into a paid period it is gone, and this
     * is the only record left that the chain began as a trial (admin /admin/free-trial, docs/features/free-trial/README.md)
     */
    #[Column(nullable: true)]
    public null|DateTimeImmutable $freeTrialStartedAt = null;

    /**
     * The trial's last known end, kept like `freeTrialStartedAt`: a paid period is one that runs past it - a trial that
     * was cancelled and lapsed never gets past it, whatever the store reports as the offer phase afterwards
     */
    #[Column(nullable: true)]
    public null|DateTimeImmutable $freeTrialEndsAt = null;

    /**
     * Google: when our server acknowledged the purchase (an unacknowledged one is refunded by Google after 3 days, H
     * §12.6); Apple: when the row was created (nothing to acknowledge). Drives the acknowledgement retry.
     */
    #[Column(nullable: true)]
    public null|DateTimeImmutable $acknowledgedAt = null;

    /**
     * The last decoded store answer, for the admin detail page only
     *
     * @var null|array<string, mixed>
     */
    #[Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    public null|array $lastSnapshot = null;

    #[Column(nullable: true)]
    public null|DateTimeImmutable $startedAt = null;

    #[Column(length: 64, nullable: true)]
    public null|string $latestTransactionId = null;

    /** The newest notification's signed date - support only, the state never comes from a notification */
    #[Column(nullable: true)]
    public null|DateTimeImmutable $lastEventSignedAt = null;

    #[Column]
    public DateTimeImmutable $lastSyncedAt;

    /**
     * Apple `inAppOwnershipType` other than PURCHASED (FAMILY_SHARED, ASSIGNED): recorded, never projected (H §11.3) -
     * Family Sharing stays off and no group subscription exists, so this is a misconfiguration
     */
    #[Column(options: ['default' => false])]
    public bool $sharedOwnership = false;

    #[Column(length: 24, nullable: true, enumType: StoreSubscriptionConflict::class)]
    public null|StoreSubscriptionConflict $conflict = null;

    /** The percentage of a discounted product, read from its id in the store's own answer; null = a standard product */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::SMALLINT, nullable: true)]
    public null|int $discountPercent = null;

    /**
     * The voucher claim that allows the discount (StoreDiscountAuthorization) - without one of its own player and of
     * exactly its percentage a discounted subscription never gives access
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|VoucherClaim $discountClaim = null;

    /**
     * Who had this chain before (review B1): an Apple chain keeps its `originalTransactionId` for life, so a resubscribe
     * from another MySpeedPuzzling account - or an admin's "Assign to player" - moves the row. Admin page only.
     *
     * @var null|list<array{from_player_id: null|string, to_player_id: string, at: string, reason: string}>
     */
    #[Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    public null|array $ownerHistory = null;

    /**
     * An admin marked this row as a test purchase by hand (a real card used by us for a test, then refunded): the admin
     * page shows it with the test purchases. Display only - access, membership, reconcile and acknowledgement ignore it.
     */
    #[Column(nullable: true)]
    public null|DateTimeImmutable $markedAsTestAt = null;

    /** The reconcile warned about this row (unacknowledged / unmapped / pending for 48 h) - once, not every run (S6) */
    #[Column(nullable: true)]
    public null|DateTimeImmutable $warnedAt = null;

    #[Column]
    public DateTimeImmutable $updatedAt;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[Column(length: 16, enumType: StoreKind::class)]
        public StoreKind $store,
        // Google documents no maximum for a purchase token - 1024 leaves room (review N4)
        #[Immutable]
        #[Column(length: 1024)]
        public string $storeKey,
        #[Immutable]
        #[Column]
        public DateTimeImmutable $createdAt,
        StoreSnapshot $snapshot,
    ) {
        $this->environment = $snapshot->environment;
        $this->productId = $snapshot->productId;
        $this->state = $snapshot->state;
        $this->lastSyncedAt = $createdAt;
        $this->updatedAt = $createdAt;
        $this->applySnapshot($snapshot, $createdAt);
    }

    /**
     * Takes the store's fresh state. Deterministic for the same snapshot: re-running a sync changes nothing but the
     * sync time. `$revokedAt` is Google's revocation notification time (subscriptionsv2 answers a revoked purchase as
     * EXPIRED, so the revocation is known only from the notification - H §11.1).
     */
    public function applySnapshot(StoreSnapshot $snapshot, DateTimeImmutable $now, null|DateTimeImmutable $revokedAt = null): void
    {
        $this->environment = $snapshot->environment;
        $this->productId = $snapshot->productId;
        $this->basePlanId = $snapshot->basePlanId;
        $this->plan = $snapshot->plan;
        $this->discountPercent = $snapshot->discountPercent;
        $this->autoRenew = $snapshot->autoRenew;
        $this->expiresAt = $snapshot->expiresAt;
        $this->graceExpiresAt = $snapshot->graceExpiresAt;
        $this->offerPhase = $snapshot->offerPhase;
        $this->offerEndsAt = $snapshot->offerEndsAt;
        $this->startedAt = $snapshot->startedAt ?? $this->startedAt;

        if ($this->offerPhase === 'free_trial') {
            $this->freeTrialStartedAt ??= $this->startedAt ?? $now;
            $this->freeTrialEndsAt = $this->offerEndsAt ?? $this->freeTrialEndsAt;
        }
        $this->latestTransactionId = $snapshot->latestTransactionId ?? $this->latestTransactionId;
        $this->linkedStoreKey = $snapshot->linkedStoreKey ?? $this->linkedStoreKey;
        $this->lastSnapshot = $snapshot->raw === [] ? $this->lastSnapshot : $snapshot->raw;
        $this->sharedOwnership = $snapshot->ownedByAnotherAccount;

        if ($snapshot->accountToken !== null && Uuid::isValid($snapshot->accountToken)) {
            $this->accountToken = Uuid::fromString($snapshot->accountToken);
        }

        $this->rememberRevocation($snapshot->revokedAt ?? $revokedAt, $snapshot->revocationReason);

        $state = $snapshot->state;

        // A revoked Google purchase reads EXPIRED - the notification told us it was a revocation (Apple reports a
        // revocation itself, and a refund it reversed may later expire as an ordinary expiry)
        if ($this->store === StoreKind::GooglePlay && $state === StoreSubscriptionState::Expired && $this->revokedAt !== null) {
            $state = StoreSubscriptionState::Revoked;
        }

        // A superseded token stays superseded once its successor has access (MembershipBillingWriter moved the writer) -
        // never a handover candidate again
        if ($this->replacedBy !== null && ($state->grantsAccess() === false || $this->replacedBy->state->grantsAccess())) {
            $state = StoreSubscriptionState::Replaced;
        }

        $this->state = $state;

        if ($state->grantsAccess()) {
            $this->endedSeenAt = null;
            $this->accessGrantedAt ??= $now;
        } else {
            $this->endedSeenAt ??= $now;
        }

        if ($snapshot->acknowledged) {
            $this->acknowledgedAt ??= $now;
        }

        $this->lastSyncedAt = $now;
        $this->updatedAt = $now;
    }

    /**
     * Access that reached its player - read before and after a sync it tells a subscription that has just started
     * (or started again after a lapse) from one that goes on
     */
    public function isRunningForItsPlayer(): bool
    {
        return $this->player !== null && $this->accessGrantedAt !== null && $this->endedSeenAt === null;
    }

    public function rememberEventSignedAt(null|DateTimeImmutable $signedAt): void
    {
        if ($signedAt !== null && ($this->lastEventSignedAt === null || $signedAt > $this->lastEventSignedAt)) {
            $this->lastEventSignedAt = $signedAt;
        }
    }

    public function replacedBy(self $newer, DateTimeImmutable $now): void
    {
        $this->replacedBy = $newer;

        if ($this->state->grantsAccess() === false || $newer->state->grantsAccess()) {
            $this->state = StoreSubscriptionState::Replaced;
            $this->endedSeenAt ??= $now;
        }

        $this->updatedAt = $now;
    }

    /**
     * Another player pays for this chain now (a resubscribe with their account token) or an admin assigned it - the
     * previous owner is kept in the history. The caller released the previous owner's membership first.
     */
    public function moveTo(Player $player, string $reason, DateTimeImmutable $now): void
    {
        $this->ownerHistory ??= [];
        $this->ownerHistory[] = [
            'from_player_id' => $this->player?->id->toString(),
            'to_player_id' => $player->id->toString(),
            'at' => $now->format(DateTimeImmutable::ATOM),
            'reason' => $reason,
        ];

        $this->player = $player;

        if (in_array($this->conflict, [StoreSubscriptionConflict::OtherAccount, StoreSubscriptionConflict::UnknownAccount, StoreSubscriptionConflict::DiscountNotAllowed], true)) {
            $this->conflict = null;
        }

        $this->warnedAt = null;
        $this->updatedAt = $now;
    }

    /**
     * Admin page only: shown with the test purchases from now on (see $markedAsTestAt)
     */
    public function markAsTest(DateTimeImmutable $now): void
    {
        $this->markedAsTestAt ??= $now;
    }

    public function unmarkAsTest(): void
    {
        $this->markedAsTestAt = null;
    }

    public function markWarned(DateTimeImmutable $now): void
    {
        $this->warnedAt = $now;
    }

    public function belongsTo(Player $player): void
    {
        $this->player = $player;

        if ($this->conflict === StoreSubscriptionConflict::UnknownAccount) {
            $this->conflict = null;
        }
    }

    public function flagConflict(null|StoreSubscriptionConflict $conflict): void
    {
        $this->conflict = $conflict;
    }

    /**
     * The player deleted their account (H §17): the row stays for the store's later notifications and support, without
     * a person behind it.
     */
    public function detachDeletedPlayer(DateTimeImmutable $now): void
    {
        $this->player = null;
        $this->conflict = null;
        $this->updatedAt = $now;
    }

    public function isDetachedFromDeletedPlayer(): bool
    {
        return $this->player === null && $this->conflict !== StoreSubscriptionConflict::UnknownAccount;
    }

    /**
     * Access counts only when the store grants it and the purchase is not a sandbox one we refuse (V1-PLAN §5.2).
     */
    public function grantsAccess(bool $acceptSandbox): bool
    {
        return $this->state->grantsAccess() && $this->isAcceptedEnvironment($acceptSandbox) && $this->isOwnPurchase() && $this->isDiscountAllowed();
    }

    public function isAliveSource(bool $acceptSandbox): bool
    {
        return $this->state->isAliveSource() && $this->isAcceptedEnvironment($acceptSandbox) && $this->isOwnPurchase() && $this->isDiscountAllowed();
    }

    /**
     * A standard product, or a discounted one tied to a claim of this very player for exactly this discount. Asked anew
     * each time, so a chain that moves to another player or changes its product loses the permission by itself.
     */
    public function isDiscountAllowed(): bool
    {
        if ($this->discountPercent === null) {
            return true;
        }

        return $this->discountClaim !== null
            && $this->player !== null
            && $this->discountClaim->player->id->equals($this->player->id)
            && $this->discountClaim->voucher->percentageDiscount === $this->discountPercent;
    }

    public function allowDiscount(VoucherClaim $claim): void
    {
        $this->discountClaim = $claim;
    }

    public function isAcceptedEnvironment(bool $acceptSandbox): bool
    {
        return $acceptSandbox || $this->environment === StoreEnvironment::Production;
    }

    private function isOwnPurchase(): bool
    {
        return $this->sharedOwnership === false;
    }

    private function rememberRevocation(null|DateTimeImmutable $revokedAt, null|string $reason): void
    {
        if ($revokedAt === null) {
            return;
        }

        if ($this->revokedAt === null || $revokedAt < $this->revokedAt) {
            $this->revokedAt = $revokedAt;
        }

        if ($reason !== null) {
            $this->revocationReason = $reason;
        }
    }
}
