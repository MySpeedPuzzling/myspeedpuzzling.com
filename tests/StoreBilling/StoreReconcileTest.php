<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use OpenSSLAsymmetricKey;
use Psr\Log\NullLogger;
use SpeedPuzzling\Web\Entity\Membership;
use SpeedPuzzling\Web\Message\ReconcileStoreSubscriptions;
use SpeedPuzzling\Web\Message\SyncStoreSubscription;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreServerApi;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreSignedDataVerifier;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingGateways;
use SpeedPuzzling\Web\Services\StoreBilling\StripeSubscriptionLiveness;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\StoreBilling\Apple\AppStoreTestPki;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\FakeStoreBillingGateway;
use SpeedPuzzling\Web\Tests\TestDouble\StoreBillingHttpMock;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreReconcileReport;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * H §12.7: the reconcile reads again what may have moved without a notification, catches up on Apple's notification
 * history, survives a store outage, and warns about what a person must look at (H §12.8).
 */
final class StoreReconcileTest extends KernelTestCase
{
    private const string BUNDLE_ID = 'com.myspeedpuzzling.app';

    private FakeStoreBillingGateway $apple;
    private FakeStoreBillingGateway $google;

    protected function setUp(): void
    {
        StoreBillingHttpMock::reset();
        $container = self::getContainer();
        $this->apple = new FakeStoreBillingGateway(StoreKind::AppStore);
        $this->google = new FakeStoreBillingGateway(StoreKind::GooglePlay);
        $container->set(StoreBillingGateways::class, new StoreBillingGateways([$this->apple, $this->google]));

        $liveness = $this->createStub(StripeSubscriptionLiveness::class);
        $liveness->method('isRunning')->willReturn(false);
        $container->set(StripeSubscriptionLiveness::class, $liveness);
    }

    public function testAMissedExpiryIsPickedUpAndEndsTheMembership(): void
    {
        $token = $this->tokenOf(PlayerFixture::PLAYER_REGULAR);
        $this->apple->answer(StoreSnapshots::make(accountToken: $token, expiresAt: TestClock::now()->modify('+1 day')));
        $this->sync(StoreKind::AppStore, '2000000000000001');
        self::assertNull($this->membershipOf(PlayerFixture::PLAYER_REGULAR)->endsAt);

        // The EXPIRED notification never reached us; the store's answer moved on
        $this->apple->answer(StoreSnapshots::make(state: StoreSubscriptionState::Expired, accountToken: $token, autoRenew: false, expiresAt: TestClock::now()->modify('-1 hour')));

        $report = $this->reconcile();

        self::assertSame(1, $report->synced);
        self::assertSame(0, $report->syncFailed);
        self::assertFalse($report->historyRead, 'no App Store Server API key in the tests');
        self::assertEquals(TestClock::now()->modify('-1 hour'), $this->membershipOf(PlayerFixture::PLAYER_REGULAR)->endsAt);
    }

    public function testASubscriptionFarFromItsRenewalIsLeftAlone(): void
    {
        $this->apple->answer(StoreSnapshots::make(accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR), expiresAt: TestClock::now()->modify('+20 days')));
        $this->sync(StoreKind::AppStore, '2000000000000001');
        $reads = $this->apple->reads;

        $report = $this->reconcile();

        self::assertSame(0, $report->synced);
        self::assertSame($reads, $this->apple->reads);
    }

    public function testAStoreOutageIsNoFailedRunAndAnUnacknowledgedGooglePurchaseIsRetried(): void
    {
        $this->google->answer(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'google-token-1', accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR), acknowledged: false));
        $this->sync(StoreKind::GooglePlay, 'google-token-1');

        // Acknowledging failed (nothing marked it acknowledged): the reconcile reads it again so the gateway acknowledges
        $this->google->failing = true;
        $report = $this->reconcile();

        self::assertSame(0, $report->synced);
        self::assertSame(1, $report->syncFailed);

        $this->google->failing = false;
        $afterRecord = count($this->google->afterRecord);
        $report = $this->reconcile();

        self::assertSame(1, $report->synced);
        self::assertCount($afterRecord + 1, $this->google->afterRecord);
        self::assertTrue($this->google->afterRecord[$afterRecord]->shouldAcknowledge);
    }

    public function testWarnsAboutPurchasesUnacknowledgedOrPendingForTwoDays(): void
    {
        $this->google->answer(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'google-token-1', accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR), acknowledged: false));
        $this->sync(StoreKind::GooglePlay, 'google-token-1');
        $this->apple->answer(StoreSnapshots::make(state: StoreSubscriptionState::Pending, storeKey: '2000000000000077', accountToken: $this->tokenOf(PlayerFixture::PLAYER_WITH_STRIPE)));
        $this->sync(StoreKind::AppStore, '2000000000000077');

        $database = self::getContainer()->get(Connection::class);
        $threeDaysAgo = TestClock::now()->modify('-3 days')->format('Y-m-d H:i:s');
        $database->executeStatement('UPDATE store_subscription SET access_granted_at = :at, created_at = :at', ['at' => $threeDaysAgo]);

        $report = $this->reconcile();

        self::assertSame(1, $report->unacknowledged);
        self::assertSame(1, $report->pending);
        self::assertSame(0, $report->unmapped);

        // Review S6: each row once - the next run (hourly at first) does not warn about them again
        $this->google->failing = true;
        $this->apple->failing = true;
        $again = $this->reconcile();
        self::assertSame(0, $again->unacknowledged);
        self::assertSame(0, $again->pending);
    }

    /**
     * Review S6: an "active" row long past its expiry (the cron did not run for days, the notifications were missed) is
     * read again - else a renewed subscription would stay without access until the next notification
     */
    public function testAnActiveRowLongPastItsExpiryIsReadAgain(): void
    {
        $token = $this->tokenOf(PlayerFixture::PLAYER_REGULAR);
        $this->apple->answer(StoreSnapshots::make(accountToken: $token, expiresAt: TestClock::now()->modify('+1 day')));
        $this->sync(StoreKind::AppStore, '2000000000000001');
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE store_subscription SET expires_at = :past',
            ['past' => TestClock::now()->modify('-10 days')->format('Y-m-d H:i:s')],
        );

        $this->apple->answer(StoreSnapshots::make(accountToken: $token, expiresAt: TestClock::now()->modify('+20 days')));
        $report = $this->reconcile();

        self::assertSame(1, $report->synced);
        self::assertEquals(TestClock::now()->modify('+20 days'), $this->membershipOf(PlayerFixture::PLAYER_REGULAR)->billingPeriodEndsAt);
    }

    public function testAppleNotificationsWeNeverProcessedAreCaughtUpFromTheHistory(): void
    {
        $pki = new AppStoreTestPki();
        $this->configureAppStoreApi($pki);

        $token = $this->tokenOf(PlayerFixture::PLAYER_REGULAR);
        $this->apple->answer(StoreSnapshots::make(accountToken: $token, expiresAt: TestClock::now()->modify('+1 month')));

        $signedPayload = $this->notificationPayload($pki, 'history-1', 'SUBSCRIBED');
        StoreBillingHttpMock::queue('POST https://api.storekit.apple.com/inApps/v1/notifications/history', [
            'notificationHistory' => [['signedPayload' => $signedPayload, 'sendAttempts' => []]],
            'hasMore' => false,
        ]);
        StoreBillingHttpMock::queue('POST https://api.storekit-sandbox.apple.com/inApps/v1/notifications/history', [
            'notificationHistory' => [],
            'hasMore' => false,
        ]);

        $report = $this->reconcile();

        self::assertTrue($report->historyRead);
        self::assertSame(1, $report->historyCaughtUp);
        self::assertNotNull($this->findMembershipOf(PlayerFixture::PLAYER_REGULAR), 'the missed SUBSCRIBED gave membership');

        // The next run sees it done and does not process it again
        StoreBillingHttpMock::queue('POST https://api.storekit.apple.com/inApps/v1/notifications/history', [
            'notificationHistory' => [['signedPayload' => $signedPayload, 'sendAttempts' => []]],
            'hasMore' => false,
        ]);
        StoreBillingHttpMock::queue('POST https://api.storekit-sandbox.apple.com/inApps/v1/notifications/history', ['notificationHistory' => [], 'hasMore' => false]);

        self::assertSame(0, $this->reconcile()->historyCaughtUp);
    }

    /**
     * `--store=google_play` (billing-runbook.md "Cron"): Google Play is reconciled while the App Store stays paused - no
     * App Store row is read, warned about or marked warned, and Apple's notification history is not asked for
     */
    public function testAGoogleOnlyRunLeavesTheAppStoreAlone(): void
    {
        $this->google->answer(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'google-token-1', accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR), acknowledged: false));
        $this->sync(StoreKind::GooglePlay, 'google-token-1');
        $this->apple->answer(StoreSnapshots::make(state: StoreSubscriptionState::Pending, storeKey: '2000000000000077', accountToken: $this->tokenOf(PlayerFixture::PLAYER_WITH_STRIPE)));
        $this->sync(StoreKind::AppStore, '2000000000000077');

        $threeDaysAgo = TestClock::now()->modify('-3 days')->format('Y-m-d H:i:s');
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE store_subscription SET access_granted_at = :at, created_at = :at', ['at' => $threeDaysAgo]);
        // Configured, so a history read would show as a request to Apple
        $this->configureAppStoreApi(new AppStoreTestPki());
        $appleReads = $this->apple->reads;
        $googleReads = $this->google->reads;

        $report = $this->reconcile([StoreKind::GooglePlay]);

        self::assertSame($appleReads, $this->apple->reads, 'No App Store row is read again');
        self::assertSame($googleReads + 1, $this->google->reads);
        self::assertSame(1, $report->synced);
        self::assertFalse($report->historyRead);
        self::assertSame([], StoreBillingHttpMock::requests(), 'Apple\'s notification history is not asked for');
        self::assertSame(1, $report->unacknowledged);
        self::assertSame(0, $report->pending, 'The App Store row is not warned about');

        // Not marked warned either: the App Store's own run still warns about it
        StoreBillingHttpMock::queue('POST https://api.storekit.apple.com/inApps/v1/notifications/history', ['notificationHistory' => [], 'hasMore' => false]);
        StoreBillingHttpMock::queue('POST https://api.storekit-sandbox.apple.com/inApps/v1/notifications/history', ['notificationHistory' => [], 'hasMore' => false]);
        $googleReads = $this->google->reads;

        $appleRun = $this->reconcile([StoreKind::AppStore]);

        self::assertSame($googleReads, $this->google->reads, 'No Google Play row is read again');
        self::assertTrue($appleRun->historyRead);
        self::assertSame(1, $appleRun->pending);
        self::assertSame(0, $appleRun->unacknowledged);
    }

    public function testTheStoresOfARun(): void
    {
        self::assertSame([StoreKind::AppStore, StoreKind::GooglePlay], new ReconcileStoreSubscriptions()->stores, 'Every store by default');
        self::assertSame([StoreKind::AppStore, StoreKind::GooglePlay], new ReconcileStoreSubscriptions(stores: [StoreKind::GooglePlay, StoreKind::AppStore, StoreKind::GooglePlay])->stores);
        self::assertSame([StoreKind::GooglePlay], new ReconcileStoreSubscriptions(stores: [StoreKind::GooglePlay])->stores);
        self::assertFalse(new ReconcileStoreSubscriptions(stores: [StoreKind::GooglePlay])->includes(StoreKind::AppStore));
    }

    /**
     * @param list<StoreKind> $stores
     */
    private function reconcile(array $stores = []): StoreReconcileReport
    {
        $report = self::getContainer()->get(MessageBusInterface::class)
            ->dispatch(new ReconcileStoreSubscriptions(stores: $stores))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(StoreReconcileReport::class, $report);

        return $report;
    }

    private function sync(StoreKind $store, string $storeKey): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SyncStoreSubscription($store, $storeKey));
    }

    private function configureAppStoreApi(AppStoreTestPki $pki): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        assert($key instanceof OpenSSLAsymmetricKey);
        openssl_pkey_export($key, $pem);
        assert(is_string($pem));

        $container = self::getContainer();
        $container->set(AppStoreServerApi::class, new AppStoreServerApi(StoreBillingHttpMock::client(), new ArrayAdapter(), new MockClock(TestClock::now()), new NullLogger(), 'KEYID12345', '57246542-96fe-1a63-e053-0824d011072a', $pem, self::BUNDLE_ID));
        $container->set(AppStoreSignedDataVerifier::class, new AppStoreSignedDataVerifier(self::BUNDLE_ID, '6700000001', new MockClock(TestClock::now()), [$pki->rootDer()]));
    }

    private function notificationPayload(AppStoreTestPki $pki, string $notificationId, string $type): string
    {
        $now = AppStoreTestPki::realTimestamp();

        return $pki->jws([
            'notificationType' => $type,
            'notificationUUID' => $notificationId,
            'signedDate' => $now * 1000,
            'data' => [
                'bundleId' => self::BUNDLE_ID,
                'appAppleId' => 6700000001,
                'environment' => 'Production',
                'signedTransactionInfo' => $pki->jws([
                    'transactionId' => '2000000000000099',
                    'originalTransactionId' => '2000000000000001',
                    'bundleId' => self::BUNDLE_ID,
                    'productId' => 'com.myspeedpuzzling.membership.monthly',
                    'purchaseDate' => ($now - 60) * 1000,
                    'expiresDate' => ($now + 30 * 86400) * 1000,
                    'inAppOwnershipType' => 'PURCHASED',
                    'environment' => 'Production',
                    'signedDate' => $now * 1000,
                ]),
            ],
        ]);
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
}
