<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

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
 * H §14: the ledger on /admin - counts and rows of real purchases, test ones apart, one row's history and snapshot, re-sync.
 */
final class StoreSubscriptionsControllerTest extends WebTestCase
{
    private KernelBrowser $browser;
    private FakeStoreBillingGateway $apple;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();

        $container = $this->browser->getContainer();
        $this->apple = new FakeStoreBillingGateway(StoreKind::AppStore);
        $container->set(StoreBillingGateways::class, new StoreBillingGateways([$this->apple, new FakeStoreBillingGateway(StoreKind::GooglePlay)]));

        $liveness = $this->createStub(StripeSubscriptionLiveness::class);
        $liveness->method('isRunning')->willReturn(false);
        $container->set(StripeSubscriptionLiveness::class, $liveness);
    }

    public function testTheAdminSeesTheLedgerAndReSyncsARow(): void
    {
        $container = $this->browser->getContainer();
        $player = $container->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        $token = $player->ensureStoreAccountToken()->toString();
        $container->get(EntityManagerInterface::class)->flush();

        $this->apple->answer(StoreSnapshots::make(accountToken: $token));
        $this->apple->answer(StoreSnapshots::make(storeKey: '2000000000000002', environment: StoreEnvironment::Sandbox));
        $bus = $container->get(MessageBusInterface::class);
        $bus->dispatch(new SyncStoreSubscription(StoreKind::AppStore, '2000000000000001'));
        $bus->dispatch(new SyncStoreSubscription(StoreKind::AppStore, '2000000000000002'));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', '/admin/store-subscriptions');

        $this->assertResponseIsSuccessful();
        self::assertSame('1', $crawler->filter('[data-testid="store-subscription-counts"] tbody td:last-child')->text(), 'the test purchase is not counted');
        self::assertCount(1, $crawler->filter('[data-testid="store-subscription-rows"] tbody tr'));
        self::assertStringNotContainsString('unknown_account', $crawler->filter('[data-testid="store-subscription-rows"]')->text(), 'the test purchase is not listed');

        $testPurchases = $crawler->filter('[data-testid="store-subscription-tests"]');
        self::assertSame('Test purchases (1)', $testPurchases->text());
        $crawler = $this->browser->click($testPurchases->link());
        self::assertCount(1, $crawler->filter('[data-testid="store-subscription-rows"] tbody tr'));
        self::assertStringContainsString('unknown_account', $crawler->filter('[data-testid="store-subscription-rows"]')->text(), 'the token-less sandbox purchase maps to nobody');

        $crawler = $this->browser->request('GET', '/admin/store-subscriptions');
        $detailLink = $crawler->filter('[data-testid="store-subscription-rows"] tbody tr a[href*="/admin/store-subscriptions/"]')->link();
        $crawler = $this->browser->click($detailLink);

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('2000000000000001', $crawler->filter('[data-testid="store-subscription-detail"]')->text());
        self::assertStringContainsString('"fixture": true', $crawler->filter('[data-testid="store-subscription-snapshot"]')->text());

        // The store now says expired: "Re-sync now" records it
        $this->apple->answer(StoreSnapshots::make(state: StoreSubscriptionState::Expired, accountToken: $token, autoRenew: false, expiresAt: TestClock::now()->modify('-1 day')));
        $this->browser->submit($crawler->filter('[data-testid="store-subscription-resync"]')->form());

        $this->assertResponseRedirects();
        $crawler = $this->browser->followRedirect();
        self::assertStringContainsString('Re-synced from the store: inactive', $crawler->text());
        self::assertStringContainsString('expired', $crawler->filter('h1')->text());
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
        $crawler = $this->browser->click($crawler->filter('[data-testid="store-subscription-rows"] tbody tr a[href*="/admin/store-subscriptions/"]')->link());
        self::assertStringContainsString('unknown_account', $crawler->filter('h1')->text());

        $form = $crawler->filter('[data-testid="store-subscription-assign"]')->form(['player' => 'player1']);
        $this->browser->submit($form);
        $crawler = $this->browser->followRedirect();

        self::assertStringContainsString('Assigned to', $crawler->text());
        self::assertStringNotContainsString('unknown_account', $crawler->filter('h1')->text());
        self::assertCount(1, $crawler->filter('[data-testid="store-subscription-owner-history"] li'));
        self::assertTrue($this->browser->getContainer()->get(GetPlayerMembership::class)->byId(PlayerFixture::PLAYER_REGULAR)->isActive(TestClock::now()));
    }

    public function testAFailingStoreChangesNothingAndSaysSo(): void
    {
        $this->apple->answer(StoreSnapshots::make());
        $this->browser->getContainer()->get(MessageBusInterface::class)->dispatch(new SyncStoreSubscription(StoreKind::AppStore, '2000000000000001'));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', '/admin/store-subscriptions');
        $crawler = $this->browser->click($crawler->filter('[data-testid="store-subscription-rows"] tbody tr a[href*="/admin/store-subscriptions/"]')->link());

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
