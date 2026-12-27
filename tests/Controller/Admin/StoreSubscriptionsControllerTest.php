<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Message\SyncStoreSubscription;
use SpeedPuzzling\Web\Query\GetPlayerMembership;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingGateways;
use SpeedPuzzling\Web\Services\StoreBilling\StripeSubscriptionLiveness;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\StoreBilling\StoreSnapshots;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\FakeStoreBillingGateway;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * H §14: the ledger on /admin - summary tiles and rows of real purchases in plain statuses, test ones apart, one row's
 * summary, history and snapshot, re-sync.
 */
final class StoreSubscriptionsControllerTest extends WebTestCase
{
    private KernelBrowser $browser;
    private FakeStoreBillingGateway $apple;
    private FakeStoreBillingGateway $google;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();

        $container = $this->browser->getContainer();
        $this->apple = new FakeStoreBillingGateway(StoreKind::AppStore);
        $this->google = new FakeStoreBillingGateway(StoreKind::GooglePlay);
        $container->set(StoreBillingGateways::class, new StoreBillingGateways([$this->apple, $this->google]));

        $liveness = $this->createStub(StripeSubscriptionLiveness::class);
        $liveness->method('isRunning')->willReturn(false);
        $container->set(StripeSubscriptionLiveness::class, $liveness);
    }

    public function testTheAdminSeesTheLedgerAndReSyncsARow(): void
    {
        $container = $this->browser->getContainer();
        $player = $container->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        $token = $player->ensureStoreAccountToken()->toString();
        $otherToken = $container->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_PRIVATE)->ensureStoreAccountToken()->toString();
        $container->get(EntityManagerInterface::class)->flush();

        $this->apple->answer(StoreSnapshots::make(accountToken: $token));
        $this->apple->answer(StoreSnapshots::make(storeKey: '2000000000000002', environment: StoreEnvironment::Sandbox));
        $this->google->answer(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'google-trial-token', accountToken: $otherToken, offerPhase: 'free_trial'));
        $bus = $container->get(MessageBusInterface::class);
        $bus->dispatch(new SyncStoreSubscription(StoreKind::AppStore, '2000000000000001'));
        $bus->dispatch(new SyncStoreSubscription(StoreKind::AppStore, '2000000000000002'));
        $bus->dispatch(new SyncStoreSubscription(StoreKind::GooglePlay, 'google-trial-token'));

        // The Google trial was bought earlier but synced last: the list goes by the purchase, never the last sync
        $container->get(Connection::class)->executeStatement(
            "UPDATE store_subscription SET created_at = created_at - INTERVAL '2 hours', updated_at = updated_at + INTERVAL '1 hour' WHERE store_key = 'google-trial-token'",
        );

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', '/admin/store-subscriptions');
        $listed = $crawler->filter('[data-testid="store-subscription-rows"] [data-row]');
        self::assertSame(['active', 'active'], $listed->each(static fn ($row): string => (string) $row->attr('data-state')));
        self::assertCount(1, $listed->eq(0)->filter('.bi-apple'), 'the newest purchase first');
        self::assertCount(1, $listed->eq(1)->filter('.bi-android2'));
        self::assertStringContainsString('bought ', $listed->eq(0)->filter('[data-purchased]')->text());

        $this->assertResponseIsSuccessful();
        $paying = $crawler->filter('[data-testid="store-subscription-summary"] [data-tile="paying"]');
        self::assertSame('1', $paying->filter('[data-count]')->text(), 'the test purchase is not counted');
        self::assertSame('1', $paying->filter('[data-store-count="app_store"]')->text());
        self::assertSame('0', $paying->filter('[data-store-count="google_play"]')->text());
        $trial = $crawler->filter('[data-tile="trial"]');
        self::assertSame('1', $trial->filter('[data-count]')->text());
        self::assertSame('0', $trial->filter('[data-store-count="app_store"]')->text());
        self::assertSame('1', $trial->filter('[data-store-count="google_play"]')->text());
        self::assertSame('0', $crawler->filter('[data-tile="attention"] [data-count]')->text());
        $trialRow = $crawler->filter('[data-testid="store-subscription-rows"] [data-row]')->reduce(static fn ($row): bool => $row->filter('[data-status="trial"]')->count() === 1);
        self::assertCount(1, $trialRow);
        self::assertStringContainsString('First payment on', $trialRow->text());
        self::assertCount(1, $trialRow->filter('.bi-android2'), 'Google Play shows as the Android icon');
        $rows = $crawler->filter('[data-testid="store-subscription-rows"] [data-row]')->reduce(static fn ($row): bool => $row->filter('[data-status="paying"]')->count() === 1);
        self::assertCount(1, $rows);
        self::assertSame('active', $rows->attr('data-state'));
        self::assertSame('Paying', $rows->filter('[data-status="paying"]')->text());
        self::assertStringContainsString('Renews on', $rows->text());
        self::assertCount(1, $rows->filter('.bi-apple'), 'the store shows as an icon');
        self::assertCount(1, $rows->filter('[data-plan="monthly"]'), 'monthly and yearly look different at first sight');
        self::assertStringContainsString('registered', $rows->filter('[data-registered]')->text(), 'when the player registered');
        self::assertCount(1, $rows->first()->filter('[data-registered-from]'), 'and where (unknown before it was recorded)');
        $chart = $crawler->filter('[data-testid="store-subscription-chart"]');
        self::assertCount(1, $chart->filter('canvas'));
        self::assertCount(1, $crawler->filter('[data-testid="store-subscription-total-chart"] canvas'), 'the running total is a chart of its own');
        self::assertSame('0 yearly · 2 monthly', preg_replace('~\s+~', ' ', trim($chart->filter('[data-new-in-period]')->text())), 'the test purchase is not in the chart');
        self::assertCount(0, $crawler->filter('[data-testid="store-subscription-rows"] [data-testid="store-subscription-test-badge"]'));
        self::assertCount(0, $crawler->filter('[data-testid="store-subscription-rows"] [data-conflict]'), 'the test purchase is not listed');
        self::assertGreaterThan(5, $crawler->filter('[data-testid="store-subscription-legend"] dd')->count(), 'every status is explained');

        $testPurchases = $crawler->filter('[data-testid="store-subscription-tests"]');
        self::assertSame('Test purchases 1', $testPurchases->text());
        $crawler = $this->browser->click($testPurchases->link());
        $rows = $crawler->filter('[data-testid="store-subscription-rows"] [data-row]');
        self::assertCount(1, $rows);
        self::assertSame('unknown_account', $rows->attr('data-conflict'), 'the token-less sandbox purchase maps to nobody');
        self::assertStringContainsString('No player', $rows->text());
        self::assertCount(1, $rows->filter('[data-testid="store-subscription-test-badge"]'));
        self::assertSame('1', $crawler->filter('[data-tile="attention"] [data-count]')->text(), 'no player = needs a look');

        $crawler = $this->browser->request('GET', '/admin/store-subscriptions?attention=1');
        self::assertSame('true', $crawler->filter('[data-testid="store-subscription-attention"]')->attr('aria-current'));
        self::assertCount(2, $crawler->filter('[data-controller~="plain-number-chart"] canvas'), 'no comma between the thousands');
        self::assertCount(0, $crawler->filter('[data-testid="store-subscription-rows"] [data-row]'), 'the real purchases need no look');

        $crawler = $this->browser->request('GET', '/admin/store-subscriptions');
        $crawler = $this->browser->click($crawler->filter('[data-testid="store-subscription-rows"] [data-row]')->reduce(static fn ($row): bool => $row->filter('[data-status="paying"]')->count() === 1)->link());

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('Paying', $crawler->filter('[data-testid="store-subscription-summary"]')->text());
        self::assertStringContainsString('Yes', $crawler->filter('[data-testid="store-subscription-access"]')->text());
        self::assertStringContainsString('2000000000000001', $crawler->filter('[data-testid="store-subscription-detail"]')->text());
        self::assertStringContainsString('"fixture": true', $crawler->filter('[data-testid="store-subscription-snapshot"]')->text());

        // The store now says expired: "Re-sync now" records it
        $this->apple->answer(StoreSnapshots::make(state: StoreSubscriptionState::Expired, accountToken: $token, autoRenew: false, expiresAt: TestClock::now()->modify('-1 day')));
        $this->browser->submit($crawler->filter('[data-testid="store-subscription-resync"]')->form());

        $this->assertResponseRedirects();
        $crawler = $this->browser->followRedirect();
        self::assertStringContainsString('Re-synced from the store: inactive', $crawler->text());
        self::assertSame('expired', $crawler->filter('h1')->attr('data-state'));
        self::assertStringContainsString('Ended on', $crawler->filter('[data-testid="store-subscription-summary"]')->text());
        self::assertStringContainsString('No', $crawler->filter('[data-testid="store-subscription-access"]')->text());
    }

    /**
     * H §14 / review B1: support moves a subscription that maps to nobody to the account that pays for it
     */
    public function testTheAdminAssignsAnUnmappedSubscriptionToAPlayer(): void
    {
        $this->apple->answer(StoreSnapshots::make());
        $this->browser->getContainer()->get(MessageBusInterface::class)->dispatch(new SyncStoreSubscription(StoreKind::AppStore, '2000000000000001'));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', '/admin/store-subscriptions');
        $crawler = $this->browser->click($crawler->filter('[data-testid="store-subscription-rows"] a[href*="/admin/store-subscriptions/"]')->link());
        self::assertSame('unknown_account', $crawler->filter('h1')->attr('data-conflict'));
        self::assertStringContainsString('No player', $crawler->filter('[data-testid="store-subscription-conflict"]')->text());

        $form = $crawler->filter('[data-testid="store-subscription-assign"]')->form(['player' => 'player1']);
        $this->browser->submit($form);
        $crawler = $this->browser->followRedirect();

        self::assertStringContainsString('Assigned to', $crawler->text());
        self::assertNull($crawler->filter('h1')->attr('data-conflict'));
        self::assertCount(1, $crawler->filter('[data-testid="store-subscription-owner-history"] li'));
        self::assertTrue($this->browser->getContainer()->get(GetPlayerMembership::class)->byId(PlayerFixture::PLAYER_REGULAR)->isActive(TestClock::now()));
    }

    /**
     * A real-card purchase made as a test (the store says production) is marked by hand: it joins the test purchases on
     * the admin page and leaves the real counts - access stays as the store says
     */
    public function testTheAdminMarksARealPurchaseAsATest(): void
    {
        $container = $this->browser->getContainer();
        $player = $container->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        $token = $player->ensureStoreAccountToken()->toString();
        $container->get(EntityManagerInterface::class)->flush();
        $this->apple->answer(StoreSnapshots::make(accountToken: $token));
        $container->get(MessageBusInterface::class)->dispatch(new SyncStoreSubscription(StoreKind::AppStore, '2000000000000001'));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', '/admin/store-subscriptions');
        self::assertCount(0, $crawler->filter('[data-testid="store-subscription-tests"]'), 'no test purchase yet');
        $crawler = $this->browser->click($crawler->filter('[data-testid="store-subscription-rows"] a[href*="/admin/store-subscriptions/"]')->link());
        self::assertCount(0, $crawler->filter('h1 [data-testid="store-subscription-test-badge"]'));

        $this->browser->submit($crawler->filter('[data-testid="store-subscription-mark-test"]')->form());
        $this->assertResponseRedirects();
        $crawler = $this->browser->followRedirect();
        self::assertStringContainsString('Marked as a test purchase', $crawler->text());
        self::assertCount(1, $crawler->filter('h1 [data-testid="store-subscription-test-badge"]'));
        self::assertStringContainsString('Not a test', $crawler->filter('[data-testid="store-subscription-mark-test"]')->text());
        self::assertTrue($container->get(GetPlayerMembership::class)->byId(PlayerFixture::PLAYER_REGULAR)->isActive(TestClock::now()), 'display only: access stays');

        $crawler = $this->browser->request('GET', '/admin/store-subscriptions');
        self::assertSame('0', $crawler->filter('[data-tile="paying"] [data-count]')->text(), 'no longer a real purchase');
        self::assertCount(0, $crawler->filter('[data-testid="store-subscription-rows"] [data-row]'));
        self::assertSame('Test purchases 1', $crawler->filter('[data-testid="store-subscription-tests"]')->text());

        $crawler = $this->browser->request('GET', '/admin/store-subscriptions?tests=1');
        self::assertSame('1', $crawler->filter('[data-tile="paying"] [data-count]')->text());
        $rows = $crawler->filter('[data-testid="store-subscription-rows"] [data-row]');
        self::assertCount(1, $rows);
        self::assertStringContainsString('by hand', (string) $rows->filter('[data-testid="store-subscription-test-badge"]')->attr('title'));

        $crawler = $this->browser->click($rows->link());
        $this->browser->submit($crawler->filter('[data-testid="store-subscription-mark-test"]')->form());
        $this->browser->followRedirect();

        $crawler = $this->browser->request('GET', '/admin/store-subscriptions');
        self::assertSame('1', $crawler->filter('[data-tile="paying"] [data-count]')->text(), 'back with the real purchases');
        self::assertCount(0, $crawler->filter('[data-testid="store-subscription-tests"]'));
    }

    public function testAFailingStoreChangesNothingAndSaysSo(): void
    {
        $this->apple->answer(StoreSnapshots::make());
        $this->browser->getContainer()->get(MessageBusInterface::class)->dispatch(new SyncStoreSubscription(StoreKind::AppStore, '2000000000000001'));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', '/admin/store-subscriptions');
        $crawler = $this->browser->click($crawler->filter('[data-testid="store-subscription-rows"] a[href*="/admin/store-subscriptions/"]')->link());

        $this->apple->failing = true;
        $this->browser->submit($crawler->filter('[data-testid="store-subscription-resync"]')->form());
        $crawler = $this->browser->followRedirect();

        self::assertStringContainsString('The store did not answer', $crawler->text());
    }

    public function testPlayersHaveNoBusinessHere(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', '/admin/store-subscriptions');

        $this->assertResponseStatusCodeSame(403);
    }
}
