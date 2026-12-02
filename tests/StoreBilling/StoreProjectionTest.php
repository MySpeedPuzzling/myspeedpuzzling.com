<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\StoreSubscription;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreProjection;
use SpeedPuzzling\Web\Value\StoreSnapshot;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;

/**
 * H §11.2: each ledger state → the membership columns, never "now".
 */
final class StoreProjectionTest extends TestCase
{
    public function testActiveWithAutoRenewRunsOnTheBillingPeriod(): void
    {
        $expiresAt = TestClock::now()->modify('+20 days');
        $projection = StoreProjection::of($this->ledger(StoreSnapshots::make(expiresAt: $expiresAt)), true);

        self::assertTrue($projection->hasAccess);
        self::assertEquals($expiresAt, $projection->billingPeriodEndsAt);
        self::assertNull($projection->endsAt);
        self::assertFalse($projection->announcesCancellation);
    }

    public function testActiveWithAutoRenewOffEndsAtExpiry(): void
    {
        $expiresAt = TestClock::now()->modify('+20 days');
        $projection = StoreProjection::of($this->ledger(StoreSnapshots::make(autoRenew: false, expiresAt: $expiresAt)), true);

        self::assertTrue($projection->hasAccess);
        self::assertNull($projection->billingPeriodEndsAt);
        self::assertEquals($expiresAt, $projection->endsAt);
        self::assertTrue($projection->announcesCancellation);
    }

    public function testAppleGraceRunsToTheGraceEnd(): void
    {
        $graceEnd = TestClock::now()->modify('+16 days');
        $projection = StoreProjection::of($this->ledger(StoreSnapshots::make(
            state: StoreSubscriptionState::Grace,
            expiresAt: TestClock::now()->modify('-1 day'),
            graceExpiresAt: $graceEnd,
        )), true);

        self::assertTrue($projection->hasAccess);
        self::assertEquals($graceEnd, $projection->billingPeriodEndsAt);
        self::assertNull($projection->endsAt);
    }

    public function testGoogleGraceRunsToTheMovedExpiry(): void
    {
        $expiresAt = TestClock::now()->modify('+5 days');
        $projection = StoreProjection::of($this->ledger(StoreSnapshots::make(
            state: StoreSubscriptionState::Grace,
            store: StoreKind::GooglePlay,
            storeKey: 'google-token',
            expiresAt: $expiresAt,
        )), true);

        self::assertEquals($expiresAt, $projection->billingPeriodEndsAt);
    }

    public function testBillingRetryKeepsTheBillingPeriodAndEndsAccessAtTheClamp(): void
    {
        $expiresAt = TestClock::now()->modify('-2 days');
        $projection = StoreProjection::of($this->ledger(StoreSnapshots::make(state: StoreSubscriptionState::BillingRetry, expiresAt: $expiresAt)), true);

        self::assertFalse($projection->hasAccess);
        self::assertTrue($projection->keepsBillingPeriod);
        self::assertEquals($expiresAt, $projection->endsAt);
        self::assertFalse($projection->announcesCancellation);
    }

    public function testExpiredWithAnExpiryStillInTheFutureIsClampedToTheFirstSyncThatSawIt(): void
    {
        // No source says Google moves expiryTime back on a chargeback (H §11.2)
        $projection = StoreProjection::of($this->ledger(StoreSnapshots::make(
            state: StoreSubscriptionState::Expired,
            store: StoreKind::GooglePlay,
            storeKey: 'google-token',
            expiresAt: TestClock::now()->modify('+10 days'),
        )), true);

        self::assertFalse($projection->hasAccess);
        self::assertNull($projection->billingPeriodEndsAt);
        self::assertEquals(TestClock::now(), $projection->endsAt);
        self::assertTrue($projection->announcesCancellation);
    }

    public function testRevokedEndsAtTheRevocation(): void
    {
        $revokedAt = TestClock::now()->modify('-3 days');
        $projection = StoreProjection::of($this->ledger(StoreSnapshots::make(
            state: StoreSubscriptionState::Revoked,
            expiresAt: TestClock::now()->modify('+10 days'),
            revokedAt: $revokedAt,
        )), true);

        self::assertFalse($projection->hasAccess);
        self::assertEquals($revokedAt, $projection->endsAt);
    }

    public function testARevocationWithoutItsDateEndsAtTheFirstSyncThatSawIt(): void
    {
        // Revoked with no revocation date known and an expiry still ahead: access must not run on to the expiry
        $projection = StoreProjection::of($this->ledger(StoreSnapshots::make(
            state: StoreSubscriptionState::Revoked,
            expiresAt: TestClock::now()->modify('+10 days'),
        )), true);

        self::assertEquals(TestClock::now(), $projection->endsAt);
    }

    public function testRefusedSandboxGivesNoAccess(): void
    {
        $subscription = $this->ledger(StoreSnapshots::make(environment: StoreEnvironment::Sandbox));

        self::assertTrue(StoreProjection::of($subscription, true)->hasAccess);

        $refused = StoreProjection::of($subscription, false);
        self::assertFalse($refused->hasAccess);
        self::assertEquals(TestClock::now(), $refused->endsAt);
    }

    public function testFamilySharedGivesNoAccess(): void
    {
        self::assertFalse(StoreProjection::of($this->ledger(StoreSnapshots::make(ownedByAnotherAccount: true)), true)->hasAccess);
    }

    public function testTheSameRowAlwaysProjectsTheSame(): void
    {
        $subscription = $this->ledger(StoreSnapshots::make(state: StoreSubscriptionState::Expired, expiresAt: TestClock::now()->modify('+3 days')));
        $first = StoreProjection::of($subscription, true);

        // A later sync of the same state changes nothing - ended_seen_at is kept
        $subscription->applySnapshot(StoreSnapshots::make(state: StoreSubscriptionState::Expired, expiresAt: TestClock::now()->modify('+3 days')), TestClock::now()->modify('+1 day'));

        self::assertEquals($first, StoreProjection::of($subscription, true));
    }

    private function ledger(StoreSnapshot $snapshot): StoreSubscription
    {
        return new StoreSubscription(Uuid::uuid7(), $snapshot->store, $snapshot->storeKey, TestClock::now(), $snapshot);
    }
}
