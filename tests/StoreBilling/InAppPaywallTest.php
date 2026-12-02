<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Results\PlayerMembership;
use SpeedPuzzling\Web\Services\StoreBilling\InAppPaywall;
use SpeedPuzzling\Web\Services\StoreBilling\StripeSubscriptionLiveness;
use SpeedPuzzling\Web\Value\BillingSource;
use SpeedPuzzling\Web\Value\LifetimeMembership;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;

/**
 * H §16.1 step 2 / §13.2: the paywall only for a player with nothing paid alive. The Stripe question fails closed - an
 * Apple purchase next to a Stripe subscription that still retries cannot be refunded by us.
 */
final class InAppPaywallTest extends TestCase
{
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-02 12:00:00');
    }

    public function testNoMembershipGetsThePaywall(): void
    {
        self::assertTrue($this->paywall()->offersTo(null, $this->now));
    }

    public function testLifetimeNever(): void
    {
        self::assertFalse($this->paywall()->offersTo($this->membership(grantedUntil: new DateTimeImmutable(LifetimeMembership::GRANTED_UNTIL)), $this->now));
    }

    public function testARunningStripeSubscriptionGetsTheStatus(): void
    {
        self::assertFalse($this->paywall()->offersTo($this->membership(stripeSubscriptionId: 'sub_1', billingPeriodEndsAt: $this->now->modify('+10 days')), $this->now));
        // Cancelled, paid period still running
        self::assertFalse($this->paywall()->offersTo($this->membership(stripeSubscriptionId: 'sub_1', endsAt: $this->now->modify('+10 days')), $this->now));
    }

    public function testFreeDaysAloneGetThePaywall(): void
    {
        $trial = $this->membership(grantedUntil: $this->now->modify('+5 days'), trialEndsAt: $this->now->modify('+5 days'));

        self::assertTrue($this->paywall()->offersTo($trial, $this->now));
        self::assertTrue(InAppPaywall::isActiveOnlyThroughGrant($trial, $this->now));
    }

    public function testAStoreSubscriptionThatIsPaidRetriedOrPendingGetsTheStatus(): void
    {
        foreach ([StoreSubscriptionState::Active, StoreSubscriptionState::Grace, StoreSubscriptionState::BillingRetry, StoreSubscriptionState::Pending] as $state) {
            $membership = $this->membership(endsAt: $this->now->modify('-1 day'), billingSource: BillingSource::AppStore, storeState: $state);
            self::assertFalse($this->paywall()->offersTo($membership, $this->now), $state->value);
        }
    }

    public function testAnEndedStoreSubscriptionGetsThePaywall(): void
    {
        $membership = $this->membership(endsAt: $this->now->modify('-1 day'), billingSource: BillingSource::GooglePlay, storeState: StoreSubscriptionState::Expired);

        self::assertTrue($this->paywall()->offersTo($membership, $this->now));
    }

    public function testAnEndedLookingStripeSubscriptionIsAskedFromStripe(): void
    {
        $paused = $this->membership(stripeSubscriptionId: 'sub_retrying', endsAt: $this->now->modify('-1 hour'));

        self::assertFalse($this->paywall(stripeRunning: true)->offersTo($paused, $this->now), 'Stripe still retries the invoice');
        self::assertTrue($this->paywall(stripeRunning: false)->offersTo($paused, $this->now));
    }

    public function testStripeNotAnsweringShowsTheStatus(): void
    {
        $liveness = $this->createStub(StripeSubscriptionLiveness::class);
        $liveness->method('isRunning')->willThrowException(new StoreApiUnavailable('down'));

        $paused = $this->membership(stripeSubscriptionId: 'sub_retrying', endsAt: $this->now->modify('-1 hour'));

        self::assertFalse((new InAppPaywall($liveness, new NullLogger()))->offersTo($paused, $this->now));
    }

    private function paywall(bool $stripeRunning = false): InAppPaywall
    {
        $liveness = $this->createStub(StripeSubscriptionLiveness::class);
        $liveness->method('isRunning')->willReturn($stripeRunning);

        return new InAppPaywall($liveness, new NullLogger());
    }

    private function membership(
        null|string $stripeSubscriptionId = null,
        null|DateTimeImmutable $endsAt = null,
        null|DateTimeImmutable $billingPeriodEndsAt = null,
        null|DateTimeImmutable $grantedUntil = null,
        null|DateTimeImmutable $trialEndsAt = null,
        null|BillingSource $billingSource = null,
        null|StoreSubscriptionState $storeState = null,
    ): PlayerMembership {
        return new PlayerMembership(
            stripeSubscriptionId: $stripeSubscriptionId,
            endsAt: $endsAt,
            billingPeriodEndsAt: $billingPeriodEndsAt,
            grantedUntil: $grantedUntil,
            trialEndsAt: $trialEndsAt,
            billingSource: $billingSource ?? ($stripeSubscriptionId !== null ? BillingSource::Stripe : BillingSource::None),
            storeSubscriptionState: $storeState,
        );
    }
}
