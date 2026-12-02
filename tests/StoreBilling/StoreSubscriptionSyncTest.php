<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Membership;
use SpeedPuzzling\Web\Entity\StoreNotification;
use SpeedPuzzling\Web\Entity\StoreSubscription;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\HandleStoreNotification;
use SpeedPuzzling\Web\Message\SyncStoreSubscription;
use SpeedPuzzling\Web\Message\UpdateMembershipSubscription;
use SpeedPuzzling\Web\Query\GetPlayerMembership;
use SpeedPuzzling\Web\Query\GetRunningStripeSubscriptionIds;
use SpeedPuzzling\Web\Repository\MembershipRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingGateways;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings;
use SpeedPuzzling\Web\Services\StoreBilling\StripeSubscriptionLiveness;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\FakeStoreBillingGateway;
use SpeedPuzzling\Web\Value\BillingSource;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreNotificationAction;
use SpeedPuzzling\Web\Value\StoreNotificationOutcome;
use SpeedPuzzling\Web\Value\StoreRecordResult;
use SpeedPuzzling\Web\Value\StoreRecordStatus;
use SpeedPuzzling\Web\Value\StoreSubscriptionConflict;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;
use Stripe\Customer;
use Stripe\Service\CustomerService;
use Stripe\Service\SubscriptionService;
use Stripe\StripeClient;
use Stripe\Subscription;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * WP1 end to end against the database, with the stores' APIs faked (H §18.1 "Handlers"): sync → record → projection,
 * mapping, idempotency, ordering, the Stripe guards and account deletion.
 */
final class StoreSubscriptionSyncTest extends KernelTestCase
{
    private FakeStoreBillingGateway $apple;
    private FakeStoreBillingGateway $google;
    private bool $stripeRunning = false;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->apple = new FakeStoreBillingGateway(StoreKind::AppStore);
        $this->google = new FakeStoreBillingGateway(StoreKind::GooglePlay);
        $container->set(StoreBillingGateways::class, new StoreBillingGateways([$this->apple, $this->google]));

        $liveness = $this->createStub(StripeSubscriptionLiveness::class);
        $liveness->method('isRunning')->willReturnCallback(fn (): bool => $this->stripeRunning);
        $container->set(StripeSubscriptionLiveness::class, $liveness);
    }

    public function testAPurchaseMappedByItsTokenCreatesTheMembership(): void
    {
        $token = $this->tokenOf(PlayerFixture::PLAYER_REGULAR);
        $this->apple->answer(StoreSnapshots::make(accountToken: $token, expiresAt: TestClock::now()->modify('+1 month')));

        $result = $this->sync(StoreKind::AppStore, '2000000000000001');

        self::assertSame(StoreRecordStatus::Active, $result->status);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $result->playerId);

        $membership = $this->membershipOf(PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($membership->isManagedByAppStore());
        self::assertEquals(TestClock::now()->modify('+1 month'), $membership->billingPeriodEndsAt);
        self::assertNull($membership->endsAt);
        self::assertNull($membership->grantedUntil);

        $read = self::getContainer()->get(GetPlayerMembership::class)->byId(PlayerFixture::PLAYER_REGULAR);
        self::assertSame(BillingSource::AppStore, $read->billingSource);
        self::assertTrue($read->hasLivingStoreSubscription());
        self::assertTrue($read->isActive(TestClock::now()));
        self::assertNull($read->planSwitchTarget(TestClock::now()));
    }

    public function testRepeatedSyncsOfTheSameStateChangeNothing(): void
    {
        $token = $this->tokenOf(PlayerFixture::PLAYER_REGULAR);
        $this->apple->answer(StoreSnapshots::make(accountToken: $token));

        $this->sync(StoreKind::AppStore, '2000000000000001');
        $first = $this->membershipOf(PlayerFixture::PLAYER_REGULAR);
        $columns = [$first->billingPeriodEndsAt, $first->endsAt, $first->renewedBillingPeriodEnd];

        $this->sync(StoreKind::AppStore, '2000000000000001');
        $this->sync(StoreKind::AppStore, '2000000000000001');

        $after = $this->membershipOf(PlayerFixture::PLAYER_REGULAR);
        self::assertEquals($columns, [$after->billingPeriodEndsAt, $after->endsAt, $after->renewedBillingPeriodEnd]);
        self::assertSame(1, $this->countRows('store_subscription'));
    }

    public function testNotificationsOutOfOrderEndInTheStoresCurrentState(): void
    {
        $token = $this->tokenOf(PlayerFixture::PLAYER_REGULAR);
        $expiresAt = TestClock::now()->modify('+1 month');

        // The store says "expired" now: a late SUBSCRIBED notification still records "expired" - the notification is
        // only a trigger, the state comes from the live read
        $this->apple->answer(StoreSnapshots::make(accountToken: $token, expiresAt: $expiresAt));
        $this->notify('n-1', 'SUBSCRIBED');
        $this->apple->answer(StoreSnapshots::make(state: StoreSubscriptionState::Expired, accountToken: $token, autoRenew: false, expiresAt: TestClock::now()->modify('-1 day')));
        $this->notify('n-3', 'EXPIRED');
        $this->notify('n-2', 'DID_CHANGE_RENEWAL_STATUS');

        $membership = $this->membershipOf(PlayerFixture::PLAYER_REGULAR);
        self::assertNull($membership->billingPeriodEndsAt);
        self::assertEquals(TestClock::now()->modify('-1 day'), $membership->endsAt);
    }

    /**
     * Jan 2026-12-02: a reversed refund gives the membership back (Apple REFUND_REVERSED - the live state is active again
     * on the same ledger row, whose revocation stays on record)
     */
    public function testAReversedAppleRefundGivesTheMembershipBack(): void
    {
        $token = $this->tokenOf(PlayerFixture::PLAYER_REGULAR);
        $expiresAt = TestClock::now()->modify('+1 month');

        $this->apple->answer(StoreSnapshots::make(accountToken: $token, expiresAt: $expiresAt));
        $this->notify('refund-0', 'SUBSCRIBED');

        $this->apple->answer(StoreSnapshots::make(state: StoreSubscriptionState::Revoked, accountToken: $token, expiresAt: $expiresAt, revokedAt: TestClock::now()->modify('-1 hour')));
        $this->notify('refund-1', 'REFUND');

        $membership = $this->membershipOf(PlayerFixture::PLAYER_REGULAR);
        self::assertEquals(TestClock::now()->modify('-1 hour'), $membership->endsAt);
        self::assertFalse(self::getContainer()->get(GetPlayerMembership::class)->byId(PlayerFixture::PLAYER_REGULAR)->isActive(TestClock::now()));

        $this->apple->answer(StoreSnapshots::make(accountToken: $token, expiresAt: $expiresAt));
        $this->notify('refund-2', 'REFUND_REVERSED');

        $membership = $this->membershipOf(PlayerFixture::PLAYER_REGULAR);
        self::assertNull($membership->endsAt);
        self::assertEquals($expiresAt, $membership->billingPeriodEndsAt);
        self::assertTrue($membership->isManagedByAppStore());
        self::assertTrue(self::getContainer()->get(GetPlayerMembership::class)->byId(PlayerFixture::PLAYER_REGULAR)->isActive(TestClock::now()));

        $ledger = $this->ledger(StoreKind::AppStore, '2000000000000001');
        self::assertSame(StoreSubscriptionState::Active, $ledger->state);
        self::assertNotNull($ledger->revokedAt, 'the refund stays on record');
        self::assertSame(1, $this->countRows('store_subscription'));
    }

    public function testADuplicateNotificationIsProcessedOnce(): void
    {
        $this->apple->answer(StoreSnapshots::make(accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR)));

        $this->notify('dup-1', 'DID_RENEW');
        $this->notify('dup-1', 'DID_RENEW');

        self::assertSame(1, $this->apple->reads);
        self::assertSame(1, $this->countRows('store_notification'));
        self::assertSame(StoreNotificationOutcome::Synced, $this->notification('dup-1')->outcome);
    }

    public function testAFailedStoreReadIsRecordedAndTheRetrySucceeds(): void
    {
        $this->apple->answer(StoreSnapshots::make(accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR)));
        $this->apple->failing = true;

        try {
            $this->notify('fail-1', 'DID_RENEW');
            self::fail('The store should be asked to deliver it again');
        } catch (HandlerFailedException $exception) {
            self::assertNotSame([], $exception->getWrappedExceptions(StoreApiUnavailable::class, true));
        }

        self::assertSame(StoreNotificationOutcome::Failed, $this->notification('fail-1')->outcome);
        self::assertSame(0, $this->countRows('store_subscription'), 'nothing written without the live read');

        $this->apple->failing = false;
        $this->notify('fail-1', 'DID_RENEW');

        self::assertSame(StoreNotificationOutcome::Synced, $this->notification('fail-1')->outcome);
        self::assertTrue($this->membershipOf(PlayerFixture::PLAYER_REGULAR)->isManagedByAppStore());
    }

    public function testAnUnknownAccountIsRecordedButNotProjectedNorAcknowledged(): void
    {
        $this->google->answer(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'token-unknown', accountToken: '6f1c39ec-9b6f-5c9a-9d55-2f3c3c4c2f00', acknowledged: false));

        $result = $this->sync(StoreKind::GooglePlay, 'token-unknown');

        self::assertSame(StoreRecordStatus::UnknownAccount, $result->status);
        self::assertFalse($result->shouldAcknowledge, 'Google refunds what we cannot deliver');
        self::assertSame(StoreSubscriptionConflict::UnknownAccount, $this->ledger(StoreKind::GooglePlay, 'token-unknown')->conflict);
    }

    public function testAMappedGooglePurchaseIsAcknowledgedByTheServer(): void
    {
        $this->google->answer(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'token-1', accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR), acknowledged: false));

        $result = $this->sync(StoreKind::GooglePlay, 'token-1');

        self::assertSame(StoreRecordStatus::Active, $result->status);
        self::assertTrue($result->shouldAcknowledge);
        self::assertCount(1, $this->google->afterRecord);
    }

    public function testAPurchaseOfAnotherAccountIsRefusedToTheClaimer(): void
    {
        $this->apple->answer(StoreSnapshots::make(accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR)));

        $result = $this->sync(StoreKind::AppStore, '2000000000000001', claimingPlayerId: PlayerFixture::PLAYER_PRIVATE);

        self::assertSame(StoreRecordStatus::OtherAccount, $result->status);
        self::assertTrue($this->membershipOf(PlayerFixture::PLAYER_REGULAR)->isManagedByAppStore(), 'recorded for its owner');
        self::assertNull($this->findMembershipOf(PlayerFixture::PLAYER_PRIVATE));
    }

    public function testATokenlessPurchaseGoesToThePlayerWhoRestoresIt(): void
    {
        $this->apple->answer(StoreSnapshots::make(accountToken: null));

        $result = $this->sync(StoreKind::AppStore, '2000000000000001', claimingPlayerId: PlayerFixture::PLAYER_REGULAR);

        self::assertSame(StoreRecordStatus::Active, $result->status);
        self::assertSame($this->tokenOf(PlayerFixture::PLAYER_REGULAR), $result->playerAccountToken, 'Apple Set App Account Token writes it next');
        self::assertNull($result->accountToken);
    }

    public function testAPendingPurchaseCreatesNoMembershipAndUsesUpNoTrial(): void
    {
        $this->apple->answer(StoreSnapshots::make(state: StoreSubscriptionState::Pending, accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR)));

        self::assertSame(StoreRecordStatus::Pending, $this->sync(StoreKind::AppStore, '2000000000000001')->status);
        self::assertNull($this->findMembershipOf(PlayerFixture::PLAYER_REGULAR));
    }

    public function testAStorePurchaseNextToALivingStripeSubscriptionDoesNotWrite(): void
    {
        $stripeMember = PlayerFixture::PLAYER_WITH_STRIPE;
        $before = $this->membershipOf($stripeMember);
        $columns = [$before->billingPeriodEndsAt, $before->endsAt];

        $this->google->answer(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'token-double', accountToken: $this->tokenOf($stripeMember), acknowledged: false));
        $result = $this->sync(StoreKind::GooglePlay, 'token-double');

        self::assertSame(StoreRecordStatus::StripeAlive, $result->status);
        self::assertTrue($result->shouldRevokeAndRefund, 'Google: revoke with a full refund at once (H §12.6)');
        self::assertFalse($result->shouldAcknowledge);

        $after = $this->membershipOf($stripeMember);
        self::assertTrue($after->isManagedByStripe());
        self::assertEquals($columns, [$after->billingPeriodEndsAt, $after->endsAt]);
        self::assertSame(StoreSubscriptionConflict::StripeAlive, $this->ledger(StoreKind::GooglePlay, 'token-double')->conflict);
    }

    public function testApplePurchaseNextToALivingStripeSubscriptionIsOnlyRecorded(): void
    {
        $this->apple->answer(StoreSnapshots::make(accountToken: $this->tokenOf(PlayerFixture::PLAYER_WITH_STRIPE)));

        $result = $this->sync(StoreKind::AppStore, '2000000000000001');

        self::assertSame(StoreRecordStatus::StripeAlive, $result->status);
        self::assertFalse($result->shouldRevokeAndRefund, 'Apple has no refund API (row A20)');
    }

    public function testStripeRetryingAPaymentCountsAsAlive(): void
    {
        // Our columns say "ended" (a failed renewal ends it at once), Stripe still retries (past_due)
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE membership SET ends_at = :past WHERE player_id = :player", ['past' => TestClock::now()->modify('-1 day')->format('Y-m-d H:i:s'), 'player' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $this->stripeRunning = true;

        $this->apple->answer(StoreSnapshots::make(accountToken: $this->tokenOf(PlayerFixture::PLAYER_WITH_STRIPE)));

        self::assertSame(StoreRecordStatus::StripeAlive, $this->sync(StoreKind::AppStore, '2000000000000001')->status);
    }

    public function testWhenStripeEndsTheWaitingStoreSubscriptionTakesOver(): void
    {
        $stripeMember = PlayerFixture::PLAYER_WITH_STRIPE;
        $this->apple->answer(StoreSnapshots::make(accountToken: $this->tokenOf($stripeMember), expiresAt: TestClock::now()->modify('+25 days')));
        $this->sync(StoreKind::AppStore, '2000000000000001');

        // Stripe reports the subscription deleted for good
        $this->stripeAnswers('sub_test_123456789', Subscription::STATUS_CANCELED, $stripeMember);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new UpdateMembershipSubscription('sub_test_123456789'));

        $membership = $this->membershipOf($stripeMember);
        self::assertTrue($membership->isManagedByAppStore(), 'the player is never paying while having no access');
        self::assertEquals(TestClock::now()->modify('+25 days'), $membership->billingPeriodEndsAt);
        self::assertNull($membership->endsAt);
        self::assertNull($this->ledger(StoreKind::AppStore, '2000000000000001')->conflict);
    }

    public function testALateStripeWebhookLeavesAStoreBilledMembershipAlone(): void
    {
        $this->apple->answer(StoreSnapshots::make(accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR)));
        $this->sync(StoreKind::AppStore, '2000000000000001');
        $before = $this->membershipOf(PlayerFixture::PLAYER_REGULAR);
        $columns = [$before->billingPeriodEndsAt, $before->endsAt];

        // A Stripe subscription of the same player shows up alive (bought on an old tab before the guard)
        $this->stripeAnswers('sub_new_web', Subscription::STATUS_ACTIVE, PlayerFixture::PLAYER_REGULAR);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new UpdateMembershipSubscription('sub_new_web'));

        $after = $this->membershipOf(PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($after->isManagedByAppStore());
        self::assertNull($after->stripeSubscriptionId);
        self::assertEquals($columns, [$after->billingPeriodEndsAt, $after->endsAt]);
    }

    public function testAnEndedStoreChainHandsTheMembershipBackToANewStripeSubscription(): void
    {
        $this->apple->answer(StoreSnapshots::make(accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR)));
        $this->sync(StoreKind::AppStore, '2000000000000001');
        $this->apple->answer(StoreSnapshots::make(state: StoreSubscriptionState::Expired, accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR), autoRenew: false, expiresAt: TestClock::now()->modify('-1 day')));
        $this->sync(StoreKind::AppStore, '2000000000000001');
        self::assertSame(StoreSubscriptionState::Expired, $this->ledger(StoreKind::AppStore, '2000000000000001')->state, 'the ledger records the end');
        self::assertFalse(self::getContainer()->get(GetPlayerMembership::class)->byId(PlayerFixture::PLAYER_REGULAR)->hasLivingStoreSubscription());

        $this->stripeAnswers('sub_new_web', Subscription::STATUS_ACTIVE, PlayerFixture::PLAYER_REGULAR);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new UpdateMembershipSubscription('sub_new_web'));

        $membership = $this->membershipOf(PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($membership->isManagedByStripe());
        self::assertSame('sub_new_web', $membership->stripeSubscriptionId);
        self::assertNull($membership->endsAt);
    }

    public function testTheStripeRefreshCronSkipsStoreBilledMemberships(): void
    {
        $query = self::getContainer()->get(GetRunningStripeSubscriptionIds::class);
        self::assertContains('sub_test_123456789', $query->all(TestClock::now()));

        // The Stripe id stays as history once a store chain writes the membership
        $this->apple->answer(StoreSnapshots::make(accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR)));
        $storeSubscriptionId = $this->sync(StoreKind::AppStore, '2000000000000001')->storeSubscriptionId;
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE membership SET store_subscription_id = NULL WHERE player_id = :regular",
            ['regular' => PlayerFixture::PLAYER_REGULAR],
        );
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE membership SET store_subscription_id = :store WHERE stripe_subscription_id = 'sub_test_123456789'",
            ['store' => $storeSubscriptionId],
        );

        self::assertNotContains('sub_test_123456789', $query->all(TestClock::now()));
    }

    public function testAGooglePlanChangeMovesTheWriterToTheNewToken(): void
    {
        $token = $this->tokenOf(PlayerFixture::PLAYER_REGULAR);
        $this->google->answer(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'token-monthly', accountToken: $token));
        $this->sync(StoreKind::GooglePlay, 'token-monthly');

        // Monthly → yearly: a new token linked to the old one (row G10)
        $this->google->answer(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'token-yearly', accountToken: $token, expiresAt: TestClock::now()->modify('+1 year'), linkedStoreKey: 'token-monthly', acknowledged: false));
        $result = $this->sync(StoreKind::GooglePlay, 'token-yearly');

        self::assertSame(StoreRecordStatus::Active, $result->status);
        self::assertTrue($result->shouldAcknowledge);
        self::assertFalse($result->shouldRevokeAndRefund);
        self::assertSame(StoreSubscriptionState::Replaced, $this->ledger(StoreKind::GooglePlay, 'token-monthly')->state);

        $membership = $this->membershipOf(PlayerFixture::PLAYER_REGULAR);
        self::assertSame('token-yearly', $membership->storeSubscription?->storeKey);
        self::assertEquals(TestClock::now()->modify('+1 year'), $membership->billingPeriodEndsAt);
    }

    public function testAPlanChangeOfAFormerStripeSubscriberIsNoSecondPaidSource(): void
    {
        // Stripe ended earlier - its id stays on the row as history
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE membership SET ends_at = :past, billing_period_ends_at = NULL WHERE player_id = :player',
            ['past' => TestClock::now()->modify('-10 days')->format('Y-m-d H:i:s'), 'player' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        $token = $this->tokenOf(PlayerFixture::PLAYER_WITH_STRIPE);
        $this->google->answer(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'token-monthly', accountToken: $token));
        self::assertSame(StoreRecordStatus::Active, $this->sync(StoreKind::GooglePlay, 'token-monthly')->status);

        $this->google->answer(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'token-yearly', accountToken: $token, expiresAt: TestClock::now()->modify('+1 year'), linkedStoreKey: 'token-monthly', acknowledged: false));
        $result = $this->sync(StoreKind::GooglePlay, 'token-yearly');

        self::assertSame(StoreRecordStatus::Active, $result->status);
        self::assertFalse($result->shouldRevokeAndRefund, 'never refund the plan change of a paying player');
        self::assertNull($this->ledger(StoreKind::GooglePlay, 'token-yearly')->conflict);

        // The new token ends later: the replaced one never takes over again
        $this->google->answer(StoreSnapshots::make(state: StoreSubscriptionState::Expired, store: StoreKind::GooglePlay, storeKey: 'token-yearly', accountToken: $token, autoRenew: false, expiresAt: TestClock::now()->modify('-1 day'), linkedStoreKey: 'token-monthly'));
        $this->sync(StoreKind::GooglePlay, 'token-yearly');

        $membership = $this->membershipOf(PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertSame('token-yearly', $membership->storeSubscription?->storeKey);
        self::assertEquals(TestClock::now()->modify('-1 day'), $membership->endsAt);
    }

    public function testRefusedSandboxPurchasesGiveNoMembershipAndAreNotAcknowledged(): void
    {
        self::getContainer()->set(StoreBillingSettings::class, new StoreBillingSettings(acceptSandbox: false));
        $this->google->answer(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'token-sandbox', accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR), environment: StoreEnvironment::Sandbox, acknowledged: false));

        $result = $this->sync(StoreKind::GooglePlay, 'token-sandbox');

        self::assertSame(StoreRecordStatus::Inactive, $result->status);
        self::assertFalse($result->shouldAcknowledge, 'Google refunds it by itself');
        self::assertNull($this->findMembershipOf(PlayerFixture::PLAYER_REGULAR));
        self::assertSame(StoreEnvironment::Sandbox, $this->ledger(StoreKind::GooglePlay, 'token-sandbox')->environment);
    }

    public function testASandboxWriterEndsAtItsNextSyncOnceSandboxIsRefused(): void
    {
        $token = $this->tokenOf(PlayerFixture::PLAYER_REGULAR);
        $this->apple->answer(StoreSnapshots::make(accountToken: $token, environment: StoreEnvironment::Sandbox));
        self::assertSame(StoreRecordStatus::Active, $this->sync(StoreKind::AppStore, '2000000000000001')->status);

        // The switch flips: a new kernel reads it (the database stays - the test's transaction)
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->setUp();
        self::getContainer()->set(StoreBillingSettings::class, new StoreBillingSettings(acceptSandbox: false));
        $this->apple->answer(StoreSnapshots::make(accountToken: $token, environment: StoreEnvironment::Sandbox));

        self::assertSame(StoreRecordStatus::Inactive, $this->sync(StoreKind::AppStore, '2000000000000001')->status);

        $membership = $this->membershipOf(PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($membership->endsAt);
        self::assertLessThanOrEqual(TestClock::now(), $membership->endsAt);
        self::assertNull($membership->billingPeriodEndsAt);
    }

    public function testSandboxPurchasesAreRecordedAsSandbox(): void
    {
        $this->apple->answer(StoreSnapshots::make(accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR), environment: StoreEnvironment::Sandbox));

        self::assertSame(StoreRecordStatus::Active, $this->sync(StoreKind::AppStore, '2000000000000001')->status, 'accepted by default (V1-PLAN §5.2)');
        self::assertSame(StoreEnvironment::Sandbox, $this->ledger(StoreKind::AppStore, '2000000000000001')->environment);
    }

    public function testDeletingTheAccountDetachesTheLedgerAndLaterNotificationsAreIgnored(): void
    {
        $token = $this->tokenOf(PlayerFixture::PLAYER_REGULAR);
        $this->apple->answer(StoreSnapshots::make(accountToken: $token));
        $this->sync(StoreKind::AppStore, '2000000000000001');

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));

        $ledger = $this->ledger(StoreKind::AppStore, '2000000000000001');
        self::assertNull($ledger->player);
        self::assertSame($token, $ledger->accountToken?->toString(), 'kept for support');

        $this->notify('after-delete', 'DID_RENEW');
        self::assertSame(StoreNotificationOutcome::IgnoredDeletedPlayer, $this->notification('after-delete')->outcome);

        // Nobody else can take it over by restoring it (V1-PLAN proposal 3 is undecided)
        $claim = $this->sync(StoreKind::AppStore, '2000000000000001', claimingPlayerId: PlayerFixture::PLAYER_PRIVATE);
        self::assertSame(StoreRecordStatus::OtherAccount, $claim->status);
    }

    /**
     * Review B1, scenario 1: a player subscribed on iOS, deleted the account, registered again and subscribes with the
     * same Apple Account - Apple keeps the chain's originalTransactionId, the new transaction carries the new account's
     * token: the row moves to the new account, which becomes a member.
     */
    public function testADeletedAccountsChainResubscribedFromANewAccountMovesToIt(): void
    {
        $old = $this->tokenOf(PlayerFixture::PLAYER_REGULAR);
        $this->apple->answer(StoreSnapshots::make(accountToken: $old));
        $this->sync(StoreKind::AppStore, '2000000000000001');
        $this->apple->answer(StoreSnapshots::make(state: StoreSubscriptionState::Expired, accountToken: $old, autoRenew: false, expiresAt: TestClock::now()->modify('-1 day')));
        $this->sync(StoreKind::AppStore, '2000000000000001');
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));

        // "The new account" - another fixture player, with its own token in the new transaction
        $new = $this->tokenOf(PlayerFixture::PLAYER_PRIVATE);
        $this->apple->answer(StoreSnapshots::make(accountToken: $new, expiresAt: TestClock::now()->modify('+1 month')));
        $this->notify('resubscribe-new-account', 'SUBSCRIBED');

        $ledger = $this->ledger(StoreKind::AppStore, '2000000000000001');
        self::assertSame(PlayerFixture::PLAYER_PRIVATE, $ledger->player?->id->toString());
        self::assertSame(StoreNotificationOutcome::Synced, $this->notification('resubscribe-new-account')->outcome);
        self::assertNotNull($ledger->ownerHistory);
        self::assertCount(1, $ledger->ownerHistory);
        self::assertNull($ledger->ownerHistory[0]['from_player_id'], 'the deleted account');
        self::assertSame(PlayerFixture::PLAYER_PRIVATE, $ledger->ownerHistory[0]['to_player_id']);

        $membership = $this->membershipOf(PlayerFixture::PLAYER_PRIVATE);
        self::assertTrue($membership->isManagedByAppStore());
        self::assertTrue(self::getContainer()->get(GetPlayerMembership::class)->byId(PlayerFixture::PLAYER_PRIVATE)->isActive(TestClock::now()));
    }

    /**
     * Review B1, scenario 2: two MySpeedPuzzling accounts on one Apple Account (a shared iPad) - A's subscription lapsed,
     * B subscribes. B pays, so B is the member; A does not become one again for free.
     */
    public function testASharedAppleAccountsLapsedChainBoughtByAnotherAccountMovesToTheBuyer(): void
    {
        $a = $this->tokenOf(PlayerFixture::PLAYER_REGULAR);
        $this->apple->answer(StoreSnapshots::make(accountToken: $a));
        $this->sync(StoreKind::AppStore, '2000000000000001');
        $this->apple->answer(StoreSnapshots::make(state: StoreSubscriptionState::Expired, accountToken: $a, autoRenew: false, expiresAt: TestClock::now()->modify('-1 day')));
        $this->sync(StoreKind::AppStore, '2000000000000001');

        $b = $this->tokenOf(PlayerFixture::PLAYER_PRIVATE);
        $this->apple->answer(StoreSnapshots::make(accountToken: $b, expiresAt: TestClock::now()->modify('+1 month')));
        $result = $this->sync(StoreKind::AppStore, '2000000000000001', claimingPlayerId: PlayerFixture::PLAYER_PRIVATE);

        self::assertSame(StoreRecordStatus::Active, $result->status);
        self::assertSame(PlayerFixture::PLAYER_PRIVATE, $result->playerId);

        $read = self::getContainer()->get(GetPlayerMembership::class);
        self::assertTrue($read->byId(PlayerFixture::PLAYER_PRIVATE)->isActive(TestClock::now()));
        self::assertFalse($read->byId(PlayerFixture::PLAYER_REGULAR)->isActive(TestClock::now()), 'A is not a member on B\'s money');
        self::assertNull($this->membershipOf(PlayerFixture::PLAYER_REGULAR)->storeSubscription, 'the chain no longer writes A\'s membership');

        $history = $this->ledger(StoreKind::AppStore, '2000000000000001')->ownerHistory;
        self::assertNotNull($history);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $history[0]['from_player_id']);
        self::assertSame('resubscribed_with_another_account', $history[0]['reason']);
    }

    public function testTheSamePlayerResubscribingKeepsTheRowAndItsHistoryEmpty(): void
    {
        $token = $this->tokenOf(PlayerFixture::PLAYER_REGULAR);
        $this->apple->answer(StoreSnapshots::make(accountToken: $token));
        $this->sync(StoreKind::AppStore, '2000000000000001');
        $this->apple->answer(StoreSnapshots::make(state: StoreSubscriptionState::Expired, accountToken: $token, autoRenew: false, expiresAt: TestClock::now()->modify('-1 day')));
        $this->sync(StoreKind::AppStore, '2000000000000001');

        $this->apple->answer(StoreSnapshots::make(accountToken: $token, expiresAt: TestClock::now()->modify('+1 month')));
        $result = $this->sync(StoreKind::AppStore, '2000000000000001');

        self::assertSame(StoreRecordStatus::Active, $result->status);
        $ledger = $this->ledger(StoreKind::AppStore, '2000000000000001');
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $ledger->player?->id->toString());
        self::assertNull($ledger->ownerHistory);
        self::assertTrue(self::getContainer()->get(GetPlayerMembership::class)->byId(PlayerFixture::PLAYER_REGULAR)->isActive(TestClock::now()));
    }

    public function testAPaidChainOfADeletedAccountWithAnUnknownTokenStaysUnbound(): void
    {
        $this->apple->answer(StoreSnapshots::make(accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR)));
        $this->sync(StoreKind::AppStore, '2000000000000001');
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));

        $this->apple->answer(StoreSnapshots::make(accountToken: '6f1b8e5a-1f6e-5c4b-9f0a-1d2c3b4a5e6f', expiresAt: TestClock::now()->modify('+1 month')));
        $result = $this->sync(StoreKind::AppStore, '2000000000000001');

        self::assertSame(StoreRecordStatus::DeletedPlayer, $result->status);
        self::assertNull($this->ledger(StoreKind::AppStore, '2000000000000001')->player);
    }

    public function testTheMembershipRowLockIsHeldUntilTheTransactionEnds(): void
    {
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        // A row of a player with a membership, locked by this test's connection until its transaction ends
        $connection->beginTransaction();
        $membership = $container->get(MembershipRepository::class)->findByPlayerIdForUpdate(PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertNotNull($membership);

        // A second connection of its own, as a concurrent writer would have
        $databaseUrl = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? null;
        self::assertIsString($databaseUrl);
        $other = \Doctrine\DBAL\DriverManager::getConnection((new \Doctrine\DBAL\Tools\DsnParser(['postgresql' => 'pdo_pgsql']))->parse($databaseUrl));

        try {
            $other->executeStatement("SET lock_timeout = '200ms'");
            $this->expectException(\Doctrine\DBAL\Exception\DriverException::class);
            $this->expectExceptionMessage('lock timeout');
            $other->executeQuery('SELECT id FROM membership WHERE id = :id FOR UPDATE', ['id' => $membership->id->toString()]);
        } finally {
            $other->close();
            $connection->rollBack();
        }
    }

    private function sync(StoreKind $store, string $storeKey, null|string $claimingPlayerId = null): StoreRecordResult
    {
        $result = self::getContainer()->get(MessageBusInterface::class)
            ->dispatch(new SyncStoreSubscription($store, $storeKey, claimingPlayerId: $claimingPlayerId))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(StoreRecordResult::class, $result);

        return $result;
    }

    private function notify(string $notificationId, string $type): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new HandleStoreNotification(
            store: StoreKind::AppStore,
            notificationId: $notificationId,
            type: $type,
            subtype: null,
            action: StoreNotificationAction::Sync,
            environment: StoreEnvironment::Production,
            storeKey: '2000000000000001',
            signedAt: TestClock::now(),
        ));
    }

    private function tokenOf(string $playerId): string
    {
        $player = self::getContainer()->get(PlayerRepository::class)->get($playerId);
        $token = $player->ensureStoreAccountToken()->toString();
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return $token;
    }

    private function membershipOf(string $playerId): Membership
    {
        $membership = $this->findMembershipOf($playerId);
        self::assertNotNull($membership);

        return $membership;
    }

    private function findMembershipOf(string $playerId): null|Membership
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $membership = $entityManager->getRepository(Membership::class)->findOneBy(['player' => $playerId]);

        if ($membership !== null) {
            $entityManager->refresh($membership);
        }

        return $membership;
    }

    private function ledger(StoreKind $store, string $storeKey): StoreSubscription
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $subscription = $entityManager->getRepository(StoreSubscription::class)->findOneBy(['store' => $store, 'storeKey' => $storeKey]);
        self::assertNotNull($subscription);
        $entityManager->refresh($subscription);

        return $subscription;
    }

    private function notification(string $notificationId): StoreNotification
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $notification = $entityManager->getRepository(StoreNotification::class)->findOneBy(['notificationId' => $notificationId]);
        self::assertNotNull($notification);
        $entityManager->refresh($notification);

        return $notification;
    }

    private function countRows(string $table): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM ' . $table);
        self::assertIsInt($count);

        return $count;
    }

    private function stripeAnswers(string $subscriptionId, string $status, string $playerId): void
    {
        $subscriptions = $this->createStub(SubscriptionService::class);
        $subscriptions->method('retrieve')->willReturn(Subscription::constructFrom([
            'id' => $subscriptionId,
            'status' => $status,
            'customer' => 'cus_store_test',
            'cancel_at_period_end' => false,
            'pause_collection' => null,
            'items' => ['data' => [['id' => 'si_test', 'current_period_end' => TestClock::now()->modify('+30 days')->getTimestamp()]]],
        ]));

        $customers = $this->createStub(CustomerService::class);
        $customers->method('retrieve')->willReturn(Customer::constructFrom([
            'id' => 'cus_store_test',
            'metadata' => ['player_id' => $playerId],
        ]));

        $stripe = $this->createStub(StripeClient::class);
        $stripe->method('__get')->willReturnCallback(static fn (string $name): mixed => match ($name) {
            'subscriptions' => $subscriptions,
            'customers' => $customers,
            default => null,
        });

        self::getContainer()->set(StripeClient::class, $stripe);
    }
}
