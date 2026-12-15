<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling;

use DateTimeImmutable;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\MembershipPlan;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreSnapshot;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;

/**
 * Store answers as the gateways normalise them - one place for the tests' defaults.
 */
final class StoreSnapshots
{
    public static function make(
        StoreSubscriptionState $state = StoreSubscriptionState::Active,
        StoreKind $store = StoreKind::AppStore,
        string $storeKey = '2000000000000001',
        null|string $accountToken = null,
        bool $autoRenew = true,
        null|DateTimeImmutable $expiresAt = null,
        StoreEnvironment $environment = StoreEnvironment::Production,
        null|DateTimeImmutable $graceExpiresAt = null,
        null|DateTimeImmutable $revokedAt = null,
        null|string $linkedStoreKey = null,
        bool $acknowledged = true,
        bool $ownedByAnotherAccount = false,
        null|string $offerPhase = null,
        null|int $discountPercent = null,
        null|DateTimeImmutable $startedAt = null,
    ): StoreSnapshot {
        return new StoreSnapshot(
            store: $store,
            environment: $environment,
            storeKey: $storeKey,
            productId: $store === StoreKind::AppStore ? 'com.myspeedpuzzling.membership.monthly' . ($discountPercent !== null ? '.d' . $discountPercent : '') : 'membership',
            plan: MembershipPlan::Monthly,
            state: $state,
            autoRenew: $autoRenew,
            expiresAt: $expiresAt ?? TestClock::now()->modify('+20 days'),
            startedAt: $startedAt ?? TestClock::now()->modify('-10 days'),
            accountToken: $accountToken,
            linkedStoreKey: $linkedStoreKey,
            basePlanId: $store === StoreKind::GooglePlay ? 'monthly' . ($discountPercent !== null ? '-d' . $discountPercent : '') : null,
            graceExpiresAt: $graceExpiresAt,
            revokedAt: $revokedAt,
            offerPhase: $offerPhase,
            offerEndsAt: $offerPhase !== null ? ($expiresAt ?? TestClock::now()->modify('+20 days')) : null,
            latestTransactionId: '2000000000000099',
            acknowledged: $acknowledged,
            ownedByAnotherAccount: $ownedByAnotherAccount,
            raw: ['fixture' => true],
            discountPercent: $discountPercent,
        );
    }
}
