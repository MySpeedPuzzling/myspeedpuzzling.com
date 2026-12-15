<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * One subscription as the store's API reported it just now (Apple: Get All Subscription Statuses, Google:
 * `purchases.subscriptionsv2.get`), normalised for both stores. Never built from a notification's own contents or from
 * what an app posted - a notification or an attach request only triggers the read that makes this (H §11, D12).
 */
final readonly class StoreSnapshot
{
    /**
     * @param list<string> $expiredAccountTokens Google `outOfAppPurchaseContext.expiredExternalAccountIdentifiers` -
     *     a resubscribe from the Play Store carries the old purchase's token there (H §12.5)
     * @param array<string, mixed> $raw the decoded store answer, kept on the ledger row for the admin page only
     */
    public function __construct(
        public StoreKind $store,
        public StoreEnvironment $environment,
        /** Apple originalTransactionId, Google purchase token */
        public string $storeKey,
        public string $productId,
        public null|MembershipPlan $plan,
        public StoreSubscriptionState $state,
        public bool $autoRenew,
        public null|DateTimeImmutable $expiresAt,
        public null|DateTimeImmutable $startedAt,
        public null|string $accountToken = null,
        public array $expiredAccountTokens = [],
        public null|string $linkedStoreKey = null,
        public null|string $basePlanId = null,
        public null|DateTimeImmutable $graceExpiresAt = null,
        public null|DateTimeImmutable $revokedAt = null,
        public null|string $revocationReason = null,
        public null|string $offerPhase = null,
        public null|DateTimeImmutable $offerEndsAt = null,
        public null|string $latestTransactionId = null,
        /** Google: true once acknowledged; Apple: always true (nothing to acknowledge) */
        public bool $acknowledged = true,
        /** Apple `inAppOwnershipType` other than PURCHASED (FAMILY_SHARED, ASSIGNED) - never projected (H §11.3) */
        public bool $ownedByAnotherAccount = false,
        public array $raw = [],
        /** The percentage in a discounted product's id, null for the standard products */
        public null|int $discountPercent = null,
    ) {
    }
}
