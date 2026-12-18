<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\StoreSubscription;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;

final class StoreSubscriptionTest extends TestCase
{
    public function testEndedSeenAtIsSetOnceAndClearedWhenAccessReturns(): void
    {
        $subscription = $this->ledger();

        $subscription->applySnapshot(StoreSnapshots::make(state: StoreSubscriptionState::BillingRetry), TestClock::now()->modify('+1 day'));
        self::assertEquals(TestClock::now()->modify('+1 day'), $subscription->endedSeenAt);

        $subscription->applySnapshot(StoreSnapshots::make(state: StoreSubscriptionState::Expired), TestClock::now()->modify('+2 days'));
        self::assertEquals(TestClock::now()->modify('+1 day'), $subscription->endedSeenAt, 'kept from the first sync without access');

        $subscription->applySnapshot(StoreSnapshots::make(), TestClock::now()->modify('+3 days'));
        self::assertNull($subscription->endedSeenAt);
        self::assertEquals(TestClock::now(), $subscription->accessGrantedAt);
    }

    public function testGoogleRevocationTurnsAnExpiredAnswerIntoRevoked(): void
    {
        $subscription = $this->ledger(StoreKind::GooglePlay);
        $revokedAt = TestClock::now()->modify('+1 hour');

        $subscription->applySnapshot(StoreSnapshots::make(state: StoreSubscriptionState::Expired, store: StoreKind::GooglePlay, storeKey: 'token-1'), TestClock::now(), $revokedAt);
        self::assertSame(StoreSubscriptionState::Revoked, $subscription->state);
        self::assertEquals($revokedAt, $subscription->revokedAt);

        // A later sync without the hint stays revoked, and a later revocation time never moves it
        $subscription->applySnapshot(StoreSnapshots::make(state: StoreSubscriptionState::Expired, store: StoreKind::GooglePlay, storeKey: 'token-1'), TestClock::now(), TestClock::now()->modify('+5 hours'));
        self::assertSame(StoreSubscriptionState::Revoked, $subscription->state);
        self::assertEquals($revokedAt, $subscription->revokedAt);
    }

    public function testAnAppleRefundThatWasReversedExpiresAsAnOrdinaryExpiry(): void
    {
        $subscription = $this->ledger();
        $subscription->applySnapshot(StoreSnapshots::make(state: StoreSubscriptionState::Revoked, storeKey: 'token-1', revokedAt: TestClock::now()->modify('-5 days')), TestClock::now());
        $subscription->applySnapshot(StoreSnapshots::make(storeKey: 'token-1'), TestClock::now());

        $subscription->applySnapshot(StoreSnapshots::make(state: StoreSubscriptionState::Expired, storeKey: 'token-1'), TestClock::now()->modify('+1 month'));

        self::assertSame(StoreSubscriptionState::Expired, $subscription->state);
    }

    public function testAnActiveTokenIsReplacedOnceItsSuccessorHasAccess(): void
    {
        $old = $this->ledger(StoreKind::GooglePlay);
        $new = $this->ledger(StoreKind::GooglePlay);

        $old->replacedBy($new, TestClock::now());
        self::assertSame(StoreSubscriptionState::Replaced, $old->state);

        // Google may still answer the old token as active for a while - it stays replaced, never a handover candidate
        $old->applySnapshot(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'token-1'), TestClock::now());
        self::assertSame(StoreSubscriptionState::Replaced, $old->state);
        self::assertFalse($old->isAliveSource(true));
    }

    public function testAcknowledgementIsRememberedOnce(): void
    {
        $subscription = $this->ledger(StoreKind::GooglePlay, acknowledged: false);
        self::assertNull($subscription->acknowledgedAt);

        $subscription->applySnapshot(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'token-1'), TestClock::now()->modify('+1 minute'));
        self::assertEquals(TestClock::now()->modify('+1 minute'), $subscription->acknowledgedAt);
    }

    public function testAReplacedTokenStaysReplaced(): void
    {
        $old = $this->ledger(StoreKind::GooglePlay);
        $new = $this->ledger(StoreKind::GooglePlay);

        $old->applySnapshot(StoreSnapshots::make(state: StoreSubscriptionState::Expired, store: StoreKind::GooglePlay, storeKey: 'token-1'), TestClock::now());
        $old->replacedBy($new, TestClock::now());
        self::assertSame(StoreSubscriptionState::Replaced, $old->state);

        $old->applySnapshot(StoreSnapshots::make(state: StoreSubscriptionState::Expired, store: StoreKind::GooglePlay, storeKey: 'token-1'), TestClock::now());
        self::assertSame(StoreSubscriptionState::Replaced, $old->state);
    }

    public function testTheAccountTokenTheStoreEchoedIsKept(): void
    {
        $token = Uuid::uuid5(Uuid::NAMESPACE_URL, 'player')->toString();
        $subscription = $this->ledger(token: $token);

        // A later answer without it (Apple renewal info missing) keeps what we know
        $subscription->applySnapshot(StoreSnapshots::make(), TestClock::now());
        self::assertSame($token, $subscription->accountToken?->toString());
    }

    public function testAFreeTrialIsRememberedAfterItTurnsIntoAPaidPeriod(): void
    {
        $subscription = $this->ledger();
        self::assertNull($subscription->freeTrialStartedAt, 'a chain bought without a trial');

        $trialStart = TestClock::now()->modify('-2 days');
        $subscription->applySnapshot(StoreSnapshots::make(offerPhase: 'free_trial', startedAt: $trialStart), TestClock::now());
        self::assertEquals($trialStart, $subscription->freeTrialStartedAt);
        self::assertEquals($subscription->offerEndsAt, $subscription->freeTrialEndsAt);
        $trialEnd = $subscription->freeTrialEndsAt;

        // The first paid period: the store no longer reports the offer, the trial stays on record
        $subscription->applySnapshot(StoreSnapshots::make(startedAt: $trialStart), TestClock::now()->modify('+1 week'));
        self::assertNull($subscription->offerPhase);
        self::assertEquals($trialStart, $subscription->freeTrialStartedAt);
        self::assertEquals($trialEnd, $subscription->freeTrialEndsAt);
    }

    private function ledger(StoreKind $store = StoreKind::AppStore, bool $acknowledged = true, null|string $token = null): StoreSubscription
    {
        $snapshot = StoreSnapshots::make(store: $store, storeKey: 'token-1', accountToken: $token, acknowledged: $acknowledged);

        return new StoreSubscription(Uuid::uuid7(), $store, 'token-1', TestClock::now(), $snapshot);
    }
}
