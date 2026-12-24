<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Events\MembershipStarted;
use SpeedPuzzling\Web\Events\MembershipSubscriptionCancelled;
use SpeedPuzzling\Web\Message\ClaimVoucher;
use SpeedPuzzling\Web\Message\NotifyAboutFailedPayment;
use SpeedPuzzling\Web\MessageHandler\NotifyWhenMembershipStarted;
use SpeedPuzzling\Web\Message\SyncStoreSubscription;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreProducts;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingGateways;
use SpeedPuzzling\Web\Services\StoreBilling\StoreTrialEligibility;
use SpeedPuzzling\Web\Services\StoreBilling\StripeSubscriptionLiveness;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\VoucherFixture;
use SpeedPuzzling\Web\Tests\FreeTrialConditions;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\StoreBilling\StoreSnapshots;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\FakeStoreBillingGateway;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * In-app billing, the web side (H §13.6, §16, §17; WP4): the paywall only for a binary that advertises
 * `store-subscription`, the status page by billing source, the web membership page of a store subscriber, the members
 * locks that lead to the paywall, the account deletion notice and the Terms' store section. The stores are faked
 * (FakeStoreBillingGateway) - store states come through the real sync, as a purchase would. What older binaries never
 * see: NativeAppPurchaseCanaryTest.
 */
final class InAppMembershipTest extends WebTestCase
{
    use FreeTrialConditions;
    use OverridesFeatureFlagEnv;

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

        // Every Stripe subscription of the fixtures that is asked about runs (fail-closed paths are unit tested)
        $liveness = $this->createStub(StripeSubscriptionLiveness::class);
        $liveness->method('isRunning')->willReturn(true);
        $container->set(StripeSubscriptionLiveness::class, $liveness);
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, StoreKind}>
     */
    public static function sellingApps(): iterable
    {
        foreach (NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS as $app => $userAgent) {
            yield $app => [$userAgent, str_contains($app, 'iOS') ? StoreKind::AppStore : StoreKind::GooglePlay];
        }
    }

    #[DataProvider('sellingApps')]
    public function testANonMemberGetsThePaywall(string $userAgent, StoreKind $store): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();

        $paywall = $crawler->filter('[data-testid="native-store-paywall"]');
        self::assertCount(1, $paywall);
        self::assertSame('store-subscription', $paywall->attr('data-controller'));
        self::assertSame($store->value, $paywall->attr('data-store-subscription-store-value'));
        self::assertSame($store === StoreKind::AppStore ? '/native/store/apple/purchases' : '/native/store/google/purchases', $paywall->attr('data-store-subscription-attach-url-value'));
        self::assertNotEmpty($paywall->attr('data-store-subscription-csrf-token-value'));
        self::assertSame('false', $paywall->attr('data-store-subscription-trial-eligible-value'), 'the store trial is switched off by default');

        $token = $this->browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR)->storeAccountToken;
        self::assertNotNull($token, 'the account token is stored before the page hands it to the store');
        self::assertSame($token->toString(), $paywall->attr('data-store-subscription-account-token-value'));

        $products = json_decode((string) $paywall->attr('data-store-subscription-products-value'), true);
        self::assertIsArray($products);
        self::assertSame(['monthly', 'yearly'], array_column($products, 'plan'));
        self::assertSame([AppStoreProducts::MONTHLY, AppStoreProducts::YEARLY], array_column($products, 'appleProductId'));
        self::assertSame(['monthly', 'yearly'], array_column($products, 'googleBasePlanId'));

        // Apple 3.1.2 / Google's subscription policy
        self::assertCount(1, $crawler->filter('[data-testid="store-paywall-legal"] a[href="/en/terms-of-service"]'));
        self::assertCount(1, $crawler->filter('[data-testid="store-paywall-legal"] a[href="/en/privacy-policy"]'));
        self::assertCount(1, $crawler->filter('[data-testid="store-restore"]'));
        self::assertStringContainsString($store === StoreKind::AppStore ? 'Apple Account' : 'Google Play', $crawler->filter('[data-testid="store-paywall-renewal"]')->text());

        $html = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString('stripe.com', $html);
        self::assertStringNotContainsString('/en/buy-membership', $html);
        self::assertStringNotContainsString('/en/memberstip/billing-portal', $html);
        self::assertStringNotContainsString('start-free-trial', $html);
        self::assertStringNotContainsString('6.00', strip_tags($html), 'no web price - the store reports its own');
        self::assertDoesNotMatchRegularExpression('/free.trial/i', strip_tags($html));

        if ($store === StoreKind::AppStore) {
            self::assertStringNotContainsString('Google Play', $html, 'App Store 2.3.10');
        }
    }

    /**
     * docs/features/mobile-apps/in-app-discounts.md: the discounted products next to the standard ones, no trial, and
     * never the voucher's code
     */
    public function testAVoucherHolderIsSoldTheDiscountedProducts(): void
    {
        $this->overrideFeatureFlagEnvValue('STORE_BILLING_DISCOUNTS_IOS', '5,20');
        $this->overrideFeatureFlagEnv('STORE_BILLING_OFFER_TRIAL', true);
        $this->registeredDaysAgo($this->browser->getContainer()->get(Connection::class), PlayerFixture::PLAYER_REGULAR, 30);
        $this->claimTwentyPercent();
        $ios = NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['iOS'];

        $paywall = $this->paywall(str_replace('MySpeedPuzzling iOS;', 'MySpeedPuzzling iOS/1.1.0;', $ios));
        self::assertSame([AppStoreProducts::MONTHLY, AppStoreProducts::YEARLY, AppStoreProducts::MONTHLY . '.d20', AppStoreProducts::YEARLY . '.d20'], $this->appleProducts($paywall));
        self::assertSame('false', $paywall->attr('data-store-subscription-blocked-value'));
        self::assertSame('false', $paywall->attr('data-store-subscription-trial-eligible-value'), 'the discounted products have no trial');
        self::assertCount(2, $paywall->filter('input[name="store_plan"]'), 'still one row per plan');
        self::assertStringContainsString('20%', $paywall->filter('[data-testid="store-paywall-discount"]')->text());
        self::assertStringNotContainsString(VoucherFixture::VOUCHER_PERCENTAGE_AVAILABLE_CODE, (string) $this->browser->getResponse()->getContent());

        // An app that ignores unknown products would sell at the full price without a word
        $paywall = $this->paywall(str_replace('MySpeedPuzzling iOS;', 'MySpeedPuzzling iOS/1.0.0;', $ios));
        self::assertSame([AppStoreProducts::MONTHLY, AppStoreProducts::YEARLY], $this->appleProducts($paywall));
        self::assertSame('true', $paywall->attr('data-store-subscription-blocked-value'));
        self::assertStringContainsString('Update the app', $paywall->filter('[data-testid="store-paywall-discount"]')->text());
    }

    public function testADiscountTheStoreDoesNotSellIsSaidAndTheFullPriceSold(): void
    {
        $this->overrideFeatureFlagEnvValue('STORE_BILLING_DISCOUNTS_IOS', '5');
        $this->claimTwentyPercent();

        $paywall = $this->paywall(str_replace('MySpeedPuzzling iOS;', 'MySpeedPuzzling iOS/1.1.0;', NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['iOS']));
        self::assertSame([AppStoreProducts::MONTHLY, AppStoreProducts::YEARLY], $this->appleProducts($paywall));
        self::assertSame('false', $paywall->attr('data-store-subscription-blocked-value'));

        $note = $paywall->filter('[data-testid="store-paywall-discount"]')->text();
        self::assertStringContainsString('full prices', $note);
        self::assertDoesNotMatchRegularExpression('/web|browser/i', $note, 'never where else to buy');
    }

    /**
     * App Review and our own test purchases see a discount before anybody else can buy it
     */
    public function testAPreviewPlayerSeesADiscountTheStoreDoesNotSellYet(): void
    {
        $this->overrideFeatureFlagEnvValue('STORE_BILLING_DISCOUNTS_IOS', '');
        $this->overrideFeatureFlagEnvValue('STORE_BILLING_DISCOUNTS_PREVIEW_PLAYERS', PlayerFixture::PLAYER_ADMIN . ', ' . PlayerFixture::PLAYER_REGULAR);
        $userAgent = str_replace('MySpeedPuzzling iOS;', 'MySpeedPuzzling iOS/1.1.0;', NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['iOS']);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        self::assertSame([AppStoreProducts::MONTHLY, AppStoreProducts::YEARLY], $this->appleProducts($this->paywall($userAgent)), 'not without a voucher');

        $this->claimTwentyPercent();
        self::assertContains(AppStoreProducts::YEARLY . '.d20', $this->appleProducts($this->paywall($userAgent)));

        $this->overrideFeatureFlagEnvValue('STORE_BILLING_DISCOUNTS_PREVIEW_PLAYERS', PlayerFixture::PLAYER_ADMIN);
        self::assertSame([AppStoreProducts::MONTHLY, AppStoreProducts::YEARLY], $this->appleProducts($this->paywall($userAgent)), 'nobody else');
    }

    private function claimTwentyPercent(): void
    {
        $this->browser->getContainer()->get(MessageBusInterface::class)->dispatch(new ClaimVoucher(PlayerFixture::PLAYER_REGULAR, VoucherFixture::VOUCHER_PERCENTAGE_AVAILABLE_CODE));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
    }

    private function paywall(string $userAgent): Crawler
    {
        $paywall = $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => $userAgent])->filter('[data-testid="native-store-paywall"]');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $paywall);

        return $paywall;
    }

    /**
     * @return array<mixed>
     */
    private function appleProducts(Crawler $paywall): array
    {
        $products = json_decode((string) $paywall->attr('data-store-subscription-products-value'), true);
        self::assertIsArray($products);

        return array_column($products, 'appleProductId');
    }

    public function testNobodyIsEligibleForTheStoreTrialWhileItIsSwitchedOff(): void
    {
        // The same rule signs Apple's intro offer eligibility - off means `allowIntroductoryOffer: false`
        $this->registeredDaysAgo($this->browser->getContainer()->get(Connection::class), PlayerFixture::PLAYER_REGULAR, 30);

        self::assertFalse($this->browser->getContainer()->get(StoreTrialEligibility::class)->isEligible(PlayerFixture::PLAYER_REGULAR));
    }

    public function testTheTrialIsOfferedOnlyWhenSwitchedOnAndTheOneRuleAllowsIt(): void
    {
        $userAgent = NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['iOS'];

        // Read when the settings service is built - before the first request of this kernel
        $this->overrideFeatureFlagEnv('STORE_BILLING_OFFER_TRIAL', true);
        $this->registeredDaysAgo($this->browser->getContainer()->get(Connection::class), PlayerFixture::PLAYER_REGULAR, 30);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertSame('true', $crawler->filter('[data-testid="native-store-paywall"]')->attr('data-store-subscription-trial-eligible-value'));

        // Jan 2026-12-02: no account-age condition for the store trial - a brand-new account gets it too
        $this->registeredDaysAgo($this->browser->getContainer()->get(Connection::class), PlayerFixture::PLAYER_REGULAR, 0);
        $crawler = $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertSame('true', $crawler->filter('[data-testid="native-store-paywall"]')->attr('data-store-subscription-trial-eligible-value'), 'no 7-day account age');

        // Anybody who ever had a membership (the web trial, a voucher, a subscription) never gets a store trial
        self::assertFalse($this->browser->getContainer()->get(StoreTrialEligibility::class)->isEligible(PlayerFixture::PLAYER_WITH_STRIPE));
    }

    public function testTheTrialBoxIsTranslatedAndNamesOnlyTheAppsOwnStore(): void
    {
        $this->overrideFeatureFlagEnv('STORE_BILLING_OFFER_TRIAL', true);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $paths = ['cs' => '/clenstvi/', 'en' => '/en/membership', 'es' => '/es/membresia', 'ja' => '/ja/メンバーシップ', 'fr' => '/fr/adhesion', 'de' => '/de/mitgliedschaft'];

        foreach ($paths as $locale => $path) {
            foreach (NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS as $app => $userAgent) {
                $crawler = $this->browser->request('GET', $path, server: ['HTTP_USER_AGENT' => $userAgent]);
                self::assertResponseIsSuccessful("{$locale} {$app}");
                $html = (string) $this->browser->getResponse()->getContent();
                $this->assertNoRawKeys($html, "{$locale} {$app} trial");

                // Shown by the page only when the store's monthly product carries the intro offer too
                $box = $crawler->filter('[data-testid="store-paywall-trial-box"]');
                self::assertCount(1, $box, "{$locale} {$app}");
                self::assertCount(1, $box->filter('button[data-store-subscription-plan-param="monthly"]'), 'the trial box buys the monthly plan');

                if (str_contains($app, 'iOS')) {
                    self::assertStringNotContainsString('Google Play', $html, "App Store 2.3.10: {$locale}");
                }
            }
        }
    }

    #[DataProvider('sellingApps')]
    public function testAWebMemberSeesTheStatusOnly(string $userAgent, StoreKind $store): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="native-store-paywall"]'));
        self::assertCount(1, $crawler->filter('[data-testid="native-membership"] .membership-status-icon--ok'));
        self::assertCount(1, $crawler->filter('[data-testid="store-billed-outside"]'));
        self::assertCount(0, $crawler->filter('[data-testid="store-manage"]'), 'nothing of theirs to manage in a store');

        $html = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString('billing-portal', $html);
        self::assertStringNotContainsString('stripe.com', $html);
        self::assertStringNotContainsString('website', strtolower($this->text($crawler->filter('[data-testid="native-membership"]'))), 'never names the website as a place to buy');
    }

    public function testAStoreSubscriberManagesInTheirOwnStoresAppOnly(): void
    {
        $this->storeSubscription(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['iOS']]);
        self::assertCount(0, $crawler->filter('[data-testid="native-store-paywall"]'));
        self::assertCount(1, $crawler->filter('[data-testid="store-manage"][data-action="store-subscription#manage"]'));
        self::assertStringContainsString('App Store', $crawler->filter('[data-testid="store-billing-line"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="store-restore"]'));

        $crawler = $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['Android']]);
        self::assertCount(0, $crawler->filter('[data-testid="native-store-paywall"]'), 'one living paid subscription per player');
        self::assertCount(0, $crawler->filter('[data-testid="store-manage"]'));
        self::assertCount(1, $crawler->filter('[data-testid="store-billed-outside"]'));
    }

    public function testTheOtherStoreIsNeverNamedInTheIosApp(): void
    {
        $this->storeSubscription(StoreKind::GooglePlay, PlayerFixture::PLAYER_REGULAR);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['iOS']]);
        self::assertStringNotContainsString('Google Play', (string) $this->browser->getResponse()->getContent());

        $crawler = $this->browser->request('GET', '/en/settings/delete-account', server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['iOS']]);
        self::assertCount(1, $crawler->filter('[data-testid="deletion-store-notice"]'), 'the deletion notice is there, without the name');
        self::assertStringNotContainsString('Google Play', (string) $this->browser->getResponse()->getContent());
    }

    public function testAPendingPurchaseIsNotBoughtASecondTime(): void
    {
        $this->storeSubscription(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, StoreSubscriptionState::Pending);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['iOS']]);
        self::assertCount(0, $crawler->filter('[data-testid="native-store-paywall"]'));
        self::assertCount(1, $crawler->filter('[data-testid="store-notice-pending"]'));
        self::assertCount(1, $crawler->filter('[data-testid="store-restore"]'));
    }

    public function testAnAppleSubscriptionNextToStripeIsShownAsASecondPayment(): void
    {
        $this->storeSubscription(StoreKind::AppStore, PlayerFixture::PLAYER_WITH_STRIPE);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['iOS']]);
        $notice = $crawler->filter('[data-testid="store-notice-second"]');
        self::assertStringContainsString('reportaproblem.apple.com', $notice->text());
        self::assertCount(0, $notice->filter('a, button'), 'the apps get the words only');

        $crawler = $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => self::WEB]);
        $notice = $crawler->filter('[data-testid="store-notice-second"]');
        self::assertStringContainsString('reportaproblem.apple.com', $notice->text(), 'the web page shows it too');
        self::assertCount(1, $notice->filter('a[href="https://apps.apple.com/account/subscriptions"]'));
    }

    /**
     * An app without the store component (or with selling switched off) can neither manage nor explain a store subscription
     */
    public function testAnAppThatCannotSellSaysNothingAboutStoreSubscriptions(): void
    {
        $this->storeSubscription(StoreKind::AppStore, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->storeSubscription(StoreKind::GooglePlay, PlayerFixture::PLAYER_REGULAR);
        $this->storeSubscription(StoreKind::GooglePlay, PlayerFixture::PLAYER_REGULAR, StoreSubscriptionState::Grace);

        foreach ([PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_REGULAR] as $playerId) {
            TestingLogin::asPlayer($this->browser, $playerId);

            foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $app => $userAgent) {
                $page = $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => $userAgent])->filter('[data-testid="native-membership"]');
                self::assertCount(1, $page, $app);
                self::assertCount(0, $page->filter('.notice, .status-line, [data-testid^="store-"]'), $app);
            }
        }
    }

    /**
     * What is most important stands above the page, once, with the button that solves it - on the web and in the app of
     * its store. "Confirm your e-mail" waits meanwhile.
     */
    public function testAPaymentProblemStandsAloneAboveThePage(): void
    {
        $this->storeSubscription(StoreKind::GooglePlay, PlayerFixture::PLAYER_REGULAR);
        $this->storeSubscription(StoreKind::GooglePlay, PlayerFixture::PLAYER_REGULAR, StoreSubscriptionState::Grace);
        $this->storeSubscription(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR);
        $this->browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE user_account SET email_verified_at = NULL WHERE user_id = (SELECT user_id FROM player WHERE id = :id)',
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['web' => self::WEB, 'Android' => NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['Android']] as $where => $userAgent) {
            $crawler = $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => $userAgent]);
            $notices = $crawler->filter('.notice:not(.is-inside)');
            self::assertCount(1, $notices, $where . ': the second subscription waits until this is solved');
            self::assertSame('store-payment-problem', $notices->attr('data-testid'), $where);
            self::assertStringContainsString('Google Play', $notices->text(), $where);
            self::assertStringContainsString('Your membership is active.', $crawler->filter('.membership-status')->text(), $where);
        }

        self::assertCount(1, $crawler->filter('.membership-offer [data-testid="store-manage"]'), 'the app: the button stays in the card');

        $crawler = $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => self::WEB]);
        self::assertCount(1, $crawler->filter('a[href="https://play.google.com/store/account/subscriptions"]'), 'not a second time in the card');
        self::assertCount(1, $crawler->filter('[data-testid="store-payment-problem"] a[href="https://play.google.com/store/account/subscriptions"]'));
    }

    /**
     * Charged by the store, no membership: the player must read why - the other store's app names no store, so it says nothing
     */
    public function testAPurchaseRefusedForItsDiscountIsExplained(): void
    {
        $this->storeSubscription(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, discountPercent: 20);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $notices = [];

        foreach (['web' => self::WEB, ...NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS] as $where => $userAgent) {
            $crawler = $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => $userAgent]);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('[data-testid="store-notice-second"]'), $where);
            $notices[$where] = $this->text($crawler->filter('[data-testid="store-notice-discount"]'));
            $this->assertNoRawKeys($notices[$where], $where);
            self::assertCount($where === 'web' ? 1 : 0, $crawler->filter('[data-testid="store-notice-discount"] a[href="https://apps.apple.com/account/subscriptions"]'), $where);
        }

        self::assertNotSame('', $notices['iOS']);
        self::assertStringStartsWith($notices['iOS'], $notices['web'], 'the same words, and the button on the web');
        self::assertSame('', $notices['Android']);
    }

    public function testTheWebPageOfAStoreSubscriberOffersNoStripeBilling(): void
    {
        $this->storeSubscription(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR);
        // A former Stripe customer: the billing portal must not come back with it
        $this->browser->getContainer()->get(Connection::class)->executeStatement(
            "UPDATE player SET stripe_customer_id = 'cus_store_test' WHERE id = :id",
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => self::WEB]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="membership-store-manage"][href="https://apps.apple.com/account/subscriptions"]'));

        $html = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString('/en/memberstip/billing-portal', $html);
        self::assertStringNotContainsString('/en/buy-membership', $html);
        self::assertStringNotContainsString('membership-plan-switch', $html);
        self::assertStringContainsString('App Store', $crawler->filter('.membership-faq')->text(), 'cancelling happens in the store');
    }

    public function testABillingRetryOnTheWebShowsTheStoreNotThePlans(): void
    {
        $this->storeSubscription(StoreKind::GooglePlay, PlayerFixture::PLAYER_REGULAR);
        $this->storeSubscription(StoreKind::GooglePlay, PlayerFixture::PLAYER_REGULAR, StoreSubscriptionState::BillingRetry);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => self::WEB]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="store-payment-problem"] [data-testid="membership-store-manage"]'));
        self::assertCount(1, $crawler->filter('[data-testid="membership-store-manage"]'));
        self::assertStringContainsString('no active membership', $crawler->filter('.membership-status')->text());
        self::assertStringNotContainsString('/en/buy-membership', (string) $this->browser->getResponse()->getContent(), 'a Stripe checkout would be refused anyway');
        self::assertCount(0, $crawler->filter('.membership-sticky'));
    }

    #[DataProvider('sellingApps')]
    public function testMembersLocksLeadToThePaywallInASellingApp(string $userAgent, StoreKind $store): void
    {
        $this->registeredDaysAgo($this->browser->getContainer()->get(Connection::class), PlayerFixture::PLAYER_REGULAR, 30);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#membersExclusiveModal a[href="/en/membership"]'));
        self::assertCount(0, $crawler->filter('#membersExclusiveModal form'), 'never the web trial');

        $crawler = $this->browser->request('GET', '/en/achievements', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertGreaterThan(0, $crawler->filter('.achievements-tease a[href="/en/membership"]')->count());
    }

    public function testTheDeletionPagesTellAnAppleSubscriberToCancelFirst(): void
    {
        $this->storeSubscription(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/settings/delete-account', server: ['HTTP_USER_AGENT' => self::WEB]);
        $notice = $crawler->filter('[data-testid="deletion-store-notice"]');
        self::assertCount(1, $notice);
        self::assertCount(1, $notice->filter('a[href="https://apps.apple.com/account/subscriptions"]'));

        $crawler = $this->browser->request('GET', '/en/settings/delete-account', server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['iOS']]);
        self::assertCount(1, $crawler->filter('[data-testid="deletion-store-notice"] [data-action="store-subscription#manage"]'), 'the App Store sheet through the bridge');
    }

    public function testAGooglePlaySubscriberIsToldTheDeletionCancelsIt(): void
    {
        $this->storeSubscription(StoreKind::GooglePlay, PlayerFixture::PLAYER_REGULAR);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/settings/delete-account', server: ['HTTP_USER_AGENT' => self::WEB]);
        self::assertStringContainsString('Google Play', $crawler->filter('[data-testid="deletion-store-notice"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="deletion-store-notice"] a'));
    }

    public function testTheWelcomeMailOfAStorePurchaseCarriesTheStore(): void
    {
        $this->storeSubscription(StoreKind::GooglePlay, PlayerFixture::PLAYER_REGULAR);

        // Domain events are queued (in memory in tests) - run the welcome mail's handler on what the purchase queued
        $started = $this->queuedEvents(MembershipStarted::class);
        self::assertCount(1, $started);
        $this->browser->getContainer()->get(NotifyWhenMembershipStarted::class)($started[0]);

        // The rendered welcome (the logged message is already rendered): the store's texts and its management link
        $messages = self::getMailerMessages();
        self::assertCount(1, $messages);
        self::assertInstanceOf(Email::class, $messages[0]);
        $html = $messages[0]->getHtmlBody();
        self::assertIsString($html);
        self::assertStringContainsString('billed by Google Play', $html);
        self::assertStringContainsString('play.google.com/store/account/subscriptions', $html);
        self::assertStringNotContainsString('download invoices', $html);
    }

    /**
     * H §11.2 / row G10: a Google plan change (a new token linked to the old one) is no cancellation - no "cancelled"
     * or "ended" mail. Pins the server's projection from the e-mail side.
     */
    public function testAGooglePlanChangeSendsNoEndedMail(): void
    {
        $this->storeSubscription(StoreKind::GooglePlay, PlayerFixture::PLAYER_REGULAR);
        self::assertCount(1, $this->queuedEvents(MembershipStarted::class), 'control: the events of a purchase are seen');
        $token = $this->browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR)->storeAccountToken?->toString();

        $this->google->answer(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'google-token-2', accountToken: $token, expiresAt: TestClock::now()->modify('+1 year'), linkedStoreKey: 'google-token-1', acknowledged: false));
        $this->browser->getContainer()->get(MessageBusInterface::class)->dispatch(new SyncStoreSubscription(StoreKind::GooglePlay, 'google-token-2'));

        self::assertSame([], $this->queuedEvents(MembershipSubscriptionCancelled::class), 'a plan change is no cancellation');
    }

    /**
     * An App Store purchase intent (NativeMembershipOpenController) names its plan: the paywall preselects it. Anything
     * else keeps monthly first.
     */
    public function testThePlanOfAPurchaseIntentIsPreselected(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $ios = NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['iOS'];

        foreach (['yearly' => 'yearly', 'monthly' => 'monthly', 'weekly' => 'monthly', '' => 'monthly'] as $plan => $checked) {
            $crawler = $this->browser->request('GET', '/en/membership' . ($plan !== '' ? '?plan=' . $plan : ''), server: ['HTTP_USER_AGENT' => $ios]);
            self::assertResponseIsSuccessful();
            self::assertSame([$checked], $crawler->filter('[data-testid="native-store-paywall"] input[name="store_plan"][checked]')->extract(['value']), "plan={$plan}");
        }
    }

    /**
     * The intent's entry while the iOS switch is off: still the membership page - the status page, nothing to buy.
     */
    public function testAPurchaseIntentWhileTheSwitchIsOffOpensTheStatusPage(): void
    {
        $this->overrideFeatureFlagEnv('STORE_BILLING_ENABLED_IOS', false);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $ios = NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['iOS'];

        $this->browser->request('GET', '/native/membership/open?plan=yearly', server: ['HTTP_USER_AGENT' => $ios]);
        self::assertResponseRedirects();

        $crawler = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="native-membership"]'));
        self::assertCount(0, $crawler->filter('[data-testid="native-store-paywall"]'));
    }

    public function testAGuestInASellingAppIsAskedToSignInFirst(): void
    {
        $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['iOS']]);

        self::assertResponseRedirects();
        $location = (string) $this->browser->getResponse()->headers->get('Location');
        // The apps' "Sign in to continue" page (LoginEntryPoint): /login is a modal route, reached by a redirect it
        // opened as an empty sheet on Android
        self::assertStringStartsWith('/native/en/sign-in-required?return=', $location);
        self::assertStringContainsString('membership', urldecode($location), 'and comes back to the paywall');
    }

    public function testEveryNewTextExistsInEveryLocale(): void
    {
        $this->storeSubscription(StoreKind::AppStore, PlayerFixture::PLAYER_WITH_STRIPE);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $paths = ['cs' => '/clenstvi/', 'en' => '/en/membership', 'es' => '/es/membresia', 'ja' => '/ja/メンバーシップ', 'fr' => '/fr/adhesion', 'de' => '/de/mitgliedschaft'];

        foreach ($paths as $locale => $path) {
            foreach (NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS as $userAgent) {
                $this->browser->request('GET', $path, server: ['HTTP_USER_AGENT' => $userAgent]);
                self::assertResponseIsSuccessful($locale);
                $this->assertNoRawKeys((string) $this->browser->getResponse()->getContent(), $locale);
            }
        }

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach ($paths as $locale => $path) {
            $this->browser->request('GET', $path, server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['iOS']]);
            $this->assertNoRawKeys((string) $this->browser->getResponse()->getContent(), "{$locale} status");
            $this->browser->request('GET', $path, server: ['HTTP_USER_AGENT' => self::WEB]);
            $this->assertNoRawKeys((string) $this->browser->getResponse()->getContent(), "{$locale} web");
        }

        foreach (['cs', 'de', 'en', 'es', 'fr', 'ja'] as $locale) {
            $terms = $this->browser->getContainer()->get(\Symfony\Component\Routing\RouterInterface::class)->generate('terms_of_service', ['_locale' => $locale]);
            $this->browser->request('GET', $terms, server: ['HTTP_USER_AGENT' => self::WEB]);
            $this->assertNoRawKeys((string) $this->browser->getResponse()->getContent(), "{$locale} terms");
        }
    }

    public function testNoFailedPaymentMailForAStoreBilledMembership(): void
    {
        // A former Stripe subscriber now billed by the App Store: the old Stripe id stays as history on the row
        $this->storeSubscription(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR);
        $this->browser->getContainer()->get(Connection::class)->executeStatement(
            "UPDATE membership SET stripe_subscription_id = 'sub_history' WHERE player_id = :id",
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );
        $before = count(self::getMailerMessages());

        $this->browser->getContainer()->get(MessageBusInterface::class)->dispatch(new NotifyAboutFailedPayment('sub_history'));

        self::assertCount($before, self::getMailerMessages(), 'never "update your card" for a store subscriber (H §13.1)');
    }

    public function testNoDeletionNoticeWithoutAStoreSubscription(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->browser->request('GET', '/en/settings/delete-account', server: ['HTTP_USER_AGENT' => self::WEB]);
        self::assertCount(0, $crawler->filter('[data-testid="deletion-store-notice"]'));
    }

    public function testTheTermsCoverStorePurchasesNamingTheAppsOwnStore(): void
    {
        // The store section is part of the Terms draft (LEGAL_TEXTS_V2, docs/features/feature_flags.md); the text in
        // force stays as it is until Jan approves the drafts (ContactControllerTest pins that)
        $this->overrideFeatureFlagEnv('LEGAL_TEXTS_V2', true);

        $crawler = $this->browser->request('GET', '/en/terms-of-service', server: ['HTTP_USER_AGENT' => self::WEB]);
        $section = $crawler->filter('[data-testid="terms-store-membership"]')->text();
        self::assertStringContainsString('App Store or Google Play', $section);
        self::assertCount(1, $crawler->filter('[data-testid="terms-membership"]'), 'the web keeps its Stripe part');
        // Refunds through the store's own page (Jan 2026-12-03), the web's refund terms only for Stripe payments, and
        // Apple's standard EULA for the iOS app next to these Terms
        $store = $crawler->filter('[data-testid="terms-store-membership"]');
        self::assertCount(1, $store->filter('a[href="https://reportaproblem.apple.com"]'));
        self::assertCount(1, $store->filter('a[href="https://support.google.com/googleplay/answer/2479637"]'));
        self::assertStringContainsString('These refund terms apply to membership paid on the website through Stripe', $crawler->filter('[data-testid="terms-membership"]')->text());
        self::assertStringContainsString('Right of withdrawal: As a consumer in the EU, you can withdraw', $crawler->filter('[data-testid="terms-membership"]')->text());
        self::assertStringContainsString('This does not limit your rights as a consumer under the law.', $store->text());
        self::assertCount(1, $crawler->filter('.terms-of-service a[href="https://www.apple.com/legal/internet-services/itunes/dev/stdeula/"]'));

        $crawler = $this->browser->request('GET', '/en/terms-of-service', server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['iOS']]);
        self::assertStringContainsString('App Store', $crawler->filter('[data-testid="terms-store-membership"]')->text());
        self::assertStringNotContainsString('Google', $crawler->filter('[data-testid="terms-store-membership"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="terms-store-membership"] a[href="https://reportaproblem.apple.com"]'));
        self::assertCount(1, $crawler->filter('.terms-of-service a[href*="itunes/dev/stdeula"]'), 'the iOS app names Apple\'s EULA');
        self::assertCount(0, $crawler->filter('[data-testid="terms-store-membership"] a[href*="google.com"]'));
        self::assertCount(0, $crawler->filter('[data-testid="terms-membership"]'));

        $crawler = $this->browser->request('GET', '/en/terms-of-service', server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS['Android']]);
        self::assertStringContainsString('Google Play', $crawler->filter('[data-testid="terms-store-membership"]')->text());
        self::assertStringNotContainsString('App Store', $crawler->filter('[data-testid="terms-store-membership"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="terms-store-membership"] a[href="https://support.google.com/googleplay/answer/2479637"]'));
        self::assertCount(0, $crawler->filter('.terms-of-service a[href*="itunes/dev/stdeula"]'), 'no Apple EULA in the Android app');
        self::assertCount(0, $crawler->filter('[data-testid="terms-store-membership"] a[href*="apple.com"]'));
    }

    private const string WEB = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';

    /**
     * A store purchase of the player as the real sync records it, with the store's answer faked
     */
    private function storeSubscription(StoreKind $store, string $playerId, StoreSubscriptionState $state = StoreSubscriptionState::Active, null|int $discountPercent = null): void
    {
        $container = $this->browser->getContainer();
        $player = $container->get(PlayerRepository::class)->get($playerId);
        $token = $player->ensureStoreAccountToken()->toString();
        $container->get(EntityManagerInterface::class)->flush();

        $storeKey = $store === StoreKind::AppStore ? '2000000000000001' : 'google-token-1';
        $gateway = $store === StoreKind::AppStore ? $this->apple : $this->google;
        $gateway->answer(StoreSnapshots::make(
            state: $state,
            store: $store,
            storeKey: $storeKey,
            accountToken: $token,
            expiresAt: TestClock::now()->modify('+20 days'),
            discountPercent: $discountPercent,
        ));

        $container->get(MessageBusInterface::class)->dispatch(new SyncStoreSubscription($store, $storeKey));
        $container->get(EntityManagerInterface::class)->clear();
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return list<T>
     */
    private function queuedEvents(string $class): array
    {
        $transport = $this->browser->getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        $events = [];

        foreach ($transport->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof $class) {
                $events[] = $envelope->getMessage();
            }
        }

        return $events;
    }

    private function assertNoRawKeys(string $html, string $where): void
    {
        foreach (['native_app.', 'membership.store.', 'terms_of_service.store', 'account_deletion.store_notice'] as $prefix) {
            self::assertStringNotContainsString($prefix, $html, "untranslated key in {$where}");
        }
    }

    private function text(Crawler $crawler): string
    {
        return $crawler->count() > 0 ? $crawler->text() : '';
    }
}
