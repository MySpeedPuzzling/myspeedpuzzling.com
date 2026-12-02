<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Membership;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\StoreSubscription;
use SpeedPuzzling\Web\Events\MembershipStarted;
use SpeedPuzzling\Web\Events\MembershipSubscriptionCancelled;
use SpeedPuzzling\Web\Events\MembershipSubscriptionRenewed;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreProjection;
use SpeedPuzzling\Web\Value\StoreSnapshot;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;

/**
 * Membership::projectStoreSubscription() - the columns and the events by state diff (H §11.2).
 */
final class MembershipStoreProjectionTest extends TestCase
{
    private StoreSubscription $subscription;
    private Membership $membership;

    protected function setUp(): void
    {
        $player = new Player(Uuid::uuid7(), 'code', null, 'Name', TestClock::now()->modify('-30 days'));
        $this->membership = new Membership(Uuid::uuid7(), $player, TestClock::now());
        $this->membership->popEvents();

        $snapshot = StoreSnapshots::make(expiresAt: TestClock::now()->modify('+1 month'));
        $this->subscription = new StoreSubscription(Uuid::uuid7(), $snapshot->store, $snapshot->storeKey, TestClock::now(), $snapshot);
        $this->membership->becomeStoreBilled($this->subscription, StoreProjection::of($this->subscription, true), TestClock::now());
    }

    public function testTheFirstProjectionWritesTheColumnsWithoutEvents(): void
    {
        self::assertEquals(TestClock::now()->modify('+1 month'), $this->membership->billingPeriodEndsAt);
        self::assertNull($this->membership->endsAt);
        self::assertEquals(TestClock::now()->modify('+1 month'), $this->membership->renewedBillingPeriodEnd);
        self::assertSame([], $this->membership->popEvents());
        self::assertTrue($this->membership->isManagedByAppStore());
        self::assertFalse($this->membership->isManagedByStripe());
    }

    public function testARenewalIsAnnouncedOncePerPeriod(): void
    {
        $this->sync(StoreSnapshots::make(expiresAt: TestClock::now()->modify('+2 months')));
        $this->sync(StoreSnapshots::make(expiresAt: TestClock::now()->modify('+2 months')));

        self::assertSame([MembershipSubscriptionRenewed::class], $this->eventClasses());
        self::assertEquals(TestClock::now()->modify('+2 months'), $this->membership->billingPeriodEndsAt);
    }

    /**
     * Review N3: a chain that lapsed and is bought again is a new start (the welcome e-mail), not a "renewal"
     */
    public function testAResubscribeAfterTheChainLapsedIsANewStart(): void
    {
        $this->sync(StoreSnapshots::make(state: StoreSubscriptionState::Expired, autoRenew: false, expiresAt: TestClock::now()->modify('-1 day')));
        $this->eventClasses();

        $this->sync(StoreSnapshots::make(expiresAt: TestClock::now()->modify('+1 month +5 days')));

        self::assertSame([MembershipStarted::class], $this->eventClasses());
        self::assertNull($this->membership->endsAt);
    }

    public function testARecoveryFromBillingRetryIsStillARenewal(): void
    {
        $this->sync(StoreSnapshots::make(state: StoreSubscriptionState::BillingRetry, expiresAt: TestClock::now()->modify('+1 month')));
        $this->eventClasses();

        $this->sync(StoreSnapshots::make(expiresAt: TestClock::now()->modify('+2 months')));

        self::assertSame([MembershipSubscriptionRenewed::class], $this->eventClasses());
    }

    public function testGoogleMovingTheExpiryDuringGraceIsNoRenewal(): void
    {
        // Google extends expiryTime while the grace period runs (row G9) - a failed payment, not a renewal
        $this->sync(StoreSnapshots::make(state: StoreSubscriptionState::Grace, store: StoreKind::GooglePlay, storeKey: 'token-1', expiresAt: TestClock::now()->modify('+1 month +3 days')));
        self::assertSame([], $this->eventClasses());

        // Recovered: the next paid period is the renewal
        $this->sync(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'token-1', expiresAt: TestClock::now()->modify('+2 months')));
        self::assertSame([MembershipSubscriptionRenewed::class], $this->eventClasses());
    }

    public function testAutoRenewOffIsAnnouncedOnceAndTheExpiryAfterItIsSilent(): void
    {
        $expiresAt = TestClock::now()->modify('+1 month');

        $this->sync(StoreSnapshots::make(autoRenew: false, expiresAt: $expiresAt));
        $this->sync(StoreSnapshots::make(autoRenew: false, expiresAt: $expiresAt));
        $this->sync(StoreSnapshots::make(state: StoreSubscriptionState::Expired, autoRenew: false, expiresAt: $expiresAt));

        self::assertSame([MembershipSubscriptionCancelled::class], $this->eventClasses());
        self::assertNull($this->membership->billingPeriodEndsAt);
    }

    public function testABillingRetryThatExpiresIsAnnouncedWhenItExpires(): void
    {
        $expiresAt = TestClock::now()->modify('-1 day');

        $this->sync(StoreSnapshots::make(state: StoreSubscriptionState::BillingRetry, expiresAt: $expiresAt));
        self::assertSame([], $this->eventClasses(), 'a failed renewal is no cancellation');
        self::assertNotNull($this->membership->billingPeriodEndsAt);
        self::assertNotNull($this->membership->endsAt);

        $this->sync(StoreSnapshots::make(state: StoreSubscriptionState::Expired, expiresAt: $expiresAt));
        self::assertSame([MembershipSubscriptionCancelled::class], $this->eventClasses());

        $this->sync(StoreSnapshots::make(state: StoreSubscriptionState::Expired, expiresAt: $expiresAt));
        self::assertSame([], $this->eventClasses());
    }

    public function testARefundTakesAccessAndItsReversalGivesItBack(): void
    {
        $this->sync(StoreSnapshots::make(state: StoreSubscriptionState::Revoked, revokedAt: TestClock::now()->modify('-1 hour')));
        self::assertEquals(TestClock::now()->modify('-1 hour'), $this->membership->endsAt);
        self::assertSame([MembershipSubscriptionCancelled::class], $this->eventClasses());

        // Apple REFUND_REVERSED: "needs to reinstate" - the live state says active again
        $this->sync(StoreSnapshots::make(expiresAt: TestClock::now()->modify('+1 month')));
        self::assertNull($this->membership->endsAt);
        self::assertEquals(TestClock::now()->modify('+1 month'), $this->membership->billingPeriodEndsAt);
    }

    public function testARefundAfterCancellingKeepsAccessOff(): void
    {
        $this->sync(StoreSnapshots::make(autoRenew: false));
        $this->sync(StoreSnapshots::make(state: StoreSubscriptionState::Revoked, autoRenew: false, revokedAt: TestClock::now()));

        self::assertEquals(TestClock::now(), $this->membership->endsAt);
        self::assertSame([MembershipSubscriptionCancelled::class], $this->eventClasses(), 'announced once, at the cancellation');
    }

    public function testGrantedUntilIsNeverWrittenAndAWebTrialCountsAsConverted(): void
    {
        $player = new Player(Uuid::uuid7(), 'trial', null, 'Trial', TestClock::now()->modify('-30 days'));
        $membership = Membership::startFreeTrial(Uuid::uuid7(), $player, TestClock::now()->modify('-2 days'), \SpeedPuzzling\Web\Value\FreeTrialSource::MembershipPage);
        $grantedUntil = $membership->grantedUntil;

        $membership->becomeStoreBilled($this->subscription, StoreProjection::of($this->subscription, true), TestClock::now());

        self::assertEquals($grantedUntil, $membership->grantedUntil);
        self::assertEquals(TestClock::now(), $membership->trialConvertedAt);
    }

    public function testBecomingStoreBilledClearsStripeDisplayFieldsAndKeepsTheStripeIdAsHistory(): void
    {
        $player = new Player(Uuid::uuid7(), 'stripe', null, 'Stripe', TestClock::now()->modify('-300 days'));
        $membership = new Membership(Uuid::uuid7(), $player, TestClock::now()->modify('-200 days'), 'sub_old', null, TestClock::now()->modify('-10 days'));
        $membership->rememberStripePrice('puzzlership_monthly', null, null);
        $membership->stripeDiscountCouponId = 'coupon';

        $membership->becomeStoreBilled($this->subscription, StoreProjection::of($this->subscription, true), TestClock::now());

        self::assertSame('sub_old', $membership->stripeSubscriptionId);
        self::assertNull($membership->stripePriceLookupKey);
        self::assertNull($membership->stripeDiscountCouponId);
        self::assertNull($membership->endsAt);
    }

    private function sync(StoreSnapshot $snapshot, null|DateTimeImmutable $now = null): void
    {
        $this->subscription->applySnapshot($snapshot, $now ?? TestClock::now());
        $this->membership->projectStoreSubscription(StoreProjection::of($this->subscription, true), $now ?? TestClock::now());
    }

    /**
     * @return list<class-string>
     */
    private function eventClasses(): array
    {
        return array_values(array_map(static fn (object $event): string => $event::class, $this->membership->popEvents()));
    }
}
