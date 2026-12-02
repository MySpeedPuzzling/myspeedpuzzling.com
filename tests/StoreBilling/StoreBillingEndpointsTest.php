<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreSignedDataVerifier;
use SpeedPuzzling\Web\Services\StoreBilling\Google\GooglePlayPushVerifier;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingGateways;
use SpeedPuzzling\Web\Services\StoreBilling\StripeSubscriptionLiveness;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\StoreBilling\Apple\AppStoreTestPki;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\FakeStoreBillingGateway;
use SpeedPuzzling\Web\Tests\TestDouble\MicrosoftIdTokenFactory;
use SpeedPuzzling\Web\Tests\TestDouble\SocialLoginHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\StoreAccountToken;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The four store billing routes over HTTP (H §12.1, §16.2 canary rows): the webhooks verify and answer the store's
 * retry semantics; the attach routes exist only for an app that advertises `store-subscription`.
 */
final class StoreBillingEndpointsTest extends WebTestCase
{
    private const string APP_WITH_COMPONENT = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS; Hotwire Native iOS; Turbo Native iOS; bridge-components: [barcode-scanner store-subscription]';
    private const string ANDROID_WITH_COMPONENT = 'MySpeedPuzzling Android; Hotwire Native Android; Turbo Native Android; bridge-components: [store-subscription]; Mozilla/5.0 (Linux; Android 15)';
    private const string APP_WITHOUT_COMPONENT = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS; Hotwire Native iOS; Turbo Native iOS; bridge-components: [barcode-scanner]';
    private const string WEB = 'Mozilla/5.0 (Macintosh) AppleWebKit/605.1.15 Version/18.0 Safari/604.1';

    private KernelBrowser $browser;
    private FakeStoreBillingGateway $apple;
    private FakeStoreBillingGateway $google;
    private AppStoreTestPki $pki;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $container = self::getContainer();

        $this->apple = new FakeStoreBillingGateway(StoreKind::AppStore);
        $this->google = new FakeStoreBillingGateway(StoreKind::GooglePlay);
        $container->set(StoreBillingGateways::class, new StoreBillingGateways([$this->apple, $this->google]));

        $liveness = $this->createStub(StripeSubscriptionLiveness::class);
        $liveness->method('isRunning')->willReturn(false);
        $container->set(StripeSubscriptionLiveness::class, $liveness);

        $this->pki = new AppStoreTestPki();
        $container->set(AppStoreSignedDataVerifier::class, new AppStoreSignedDataVerifier('com.myspeedpuzzling.app', '6700000001', $container->get('clock'), [$this->pki->rootDer()]));

        SocialLoginHttpMock::reset();
        // The test JWKS key is made per process - a JWKS cached by an earlier run would carry another key under its kid
        $container->get('social_login_state_cache')->deleteItem(GooglePlayPushVerifier::JWKS_CACHE_KEY);
    }

    public function testAnAppleNotificationSyncsTheSubscription(): void
    {
        $this->apple->answer(StoreSnapshots::make(accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR)));

        $this->postAppleNotification('apple-n-1');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $this->apple->reads);
        self::assertSame('active', $this->ledgerState());

        // A repeated delivery is answered without a second read
        $this->postAppleNotification('apple-n-1');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $this->apple->reads);
    }

    public function testAppleTestAndMisconfigurationNotificationsAreRecordedWithoutASync(): void
    {
        $test = $this->notificationPayload('apple-test');
        $test['notificationType'] = 'TEST';
        unset($test['data']['signedTransactionInfo']);
        $this->postApple($test);
        self::assertResponseStatusCodeSame(200);

        $oneTime = $this->notificationPayload('apple-one-time');
        $oneTime['notificationType'] = 'ONE_TIME_CHARGE';
        $this->postApple($oneTime);
        self::assertResponseStatusCodeSame(200);

        self::assertSame(0, $this->apple->reads);
        self::assertSame(
            [['notification_id' => 'apple-one-time', 'outcome' => 'ignored_unknown'], ['notification_id' => 'apple-test', 'outcome' => 'test']],
            self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT notification_id, outcome FROM store_notification ORDER BY notification_id'),
        );
    }

    public function testAStripeCheckoutIsRefusedNextToALivingStoreSubscription(): void
    {
        // A former Stripe subscriber who bought in the app meanwhile, then opens an old web tab
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE membership SET ends_at = :past, billing_period_ends_at = NULL WHERE player_id = :player',
            ['past' => TestClock::now()->modify('-10 days')->format('Y-m-d H:i:s'), 'player' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        $this->apple->answer(StoreSnapshots::make(accountToken: $this->tokenOf(PlayerFixture::PLAYER_WITH_STRIPE)));
        $this->postAppleNotification('apple-n-stripe');
        self::assertResponseStatusCodeSame(200);

        $prices = $this->createStub(\Stripe\Service\PriceService::class);
        $prices->method('all')->willReturn(\Stripe\Collection::constructFrom(['object' => 'list', 'data' => [['id' => 'price_monthly', 'object' => 'price', 'lookup_key' => 'puzzlership_monthly']]]));
        $stripe = $this->createStub(\Stripe\StripeClient::class);
        $stripe->method('__get')->willReturnCallback(static fn (string $name): mixed => match ($name) {
            'prices' => $prices,
            default => self::fail('No Stripe call but the price lookup: ' . $name),
        });
        self::getContainer()->set(\Stripe\StripeClient::class, $stripe);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('GET', '/en/buy-membership/monthly', server: ['HTTP_USER_AGENT' => self::WEB]);

        self::assertResponseRedirects();
        self::assertStringNotContainsString('checkout.stripe.com', (string) $this->browser->getResponse()->headers->get('Location'));
    }

    public function testAnAppleNotificationIsRetriedWhileTheApiIsDown(): void
    {
        $this->apple->failing = true;

        $this->postAppleNotification('apple-n-down');

        self::assertResponseStatusCodeSame(503);
    }

    /**
     * Review S2: the store does not know the purchase for good - answered 2xx and recorded as final, never a week of
     * redeliveries
     */
    public function testANotificationAboutAPurchaseTheStoreNoLongerKnowsIsFinal(): void
    {
        $this->apple->gone = true;

        $this->postAppleNotification('apple-n-gone');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('ignored_unknown', self::getContainer()->get(Connection::class)->fetchOne("SELECT outcome FROM store_notification WHERE notification_id = 'apple-n-gone'"));
    }

    public function testAnAttachOfAPurchaseTheStoreDoesNotKnowAnswersInactive(): void
    {
        $this->google->gone = true;
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $csrf = $this->csrfToken();

        $this->browser->request('POST', '/native/store/google/purchases', server: ['HTTP_USER_AGENT' => self::ANDROID_WITH_COMPONENT, 'CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'purchaseToken' => 'made-up-token',
            'productId' => 'membership',
            'csrfToken' => $csrf,
        ]));

        self::assertResponseIsSuccessful();
        self::assertSame(['result' => 'inactive'], json_decode((string) $this->browser->getResponse()->getContent(), true));
    }

    public function testAForgedAppleNotificationChangesNothing(): void
    {
        $forger = new AppStoreTestPki();
        $this->browser->request('POST', '/webhooks/app-store', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'signedPayload' => $forger->jws($this->notificationPayload('apple-forged')),
        ]));

        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, $this->apple->reads);
        self::assertSame(0, self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM store_notification'));
    }

    public function testAGooglePushIsAuthenticatedAndSynced(): void
    {
        $this->google->answer(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'google-token-1', accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR), acknowledged: false));
        SocialLoginHttpMock::queue(MicrosoftIdTokenFactory::jwksResponse());

        $this->postGooglePush('google-n-1', $this->googleToken([]));

        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $this->google->reads);
        self::assertTrue($this->google->afterRecord[0]->shouldAcknowledge);
    }

    public function testAGooglePushWithAWrongAudienceIsRejected(): void
    {
        SocialLoginHttpMock::queue(MicrosoftIdTokenFactory::jwksResponse());

        $this->postGooglePush('google-n-2', $this->googleToken(['aud' => 'https://evil.example/']));

        self::assertResponseStatusCodeSame(401);
        self::assertSame(0, $this->google->reads);
    }

    public function testTheAttachRoutesDoNotExistOnTheWeb(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['/native/store/apple/purchases', '/native/store/google/purchases'] as $path) {
            $this->browser->request('POST', $path, server: ['HTTP_USER_AGENT' => self::WEB, 'CONTENT_TYPE' => 'application/json'], content: '{}');
            self::assertResponseStatusCodeSame(404, $path);
        }

        $this->browser->request('GET', '/native/store/apple/intro-eligibility?productId=com.myspeedpuzzling.membership.monthly&appTransactionId=1', server: ['HTTP_USER_AGENT' => self::WEB]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheAttachRoutesDoNotExistForAnAppThatCannotBuy(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('POST', '/native/store/apple/purchases', server: ['HTTP_USER_AGENT' => self::APP_WITHOUT_COMPONENT, 'CONTENT_TYPE' => 'application/json'], content: '{}');

        self::assertResponseStatusCodeSame(404);
    }

    public function testTheAppAttachesAnApplePurchase(): void
    {
        $token = $this->tokenOf(PlayerFixture::PLAYER_REGULAR);
        $this->apple->answer(StoreSnapshots::make(accountToken: $token));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('POST', '/native/store/apple/purchases', server: ['HTTP_USER_AGENT' => self::APP_WITH_COMPONENT, 'CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'jws' => $this->pki->jws($this->transactionPayload($token)),
            'csrfToken' => $this->csrfToken(),
        ]));

        self::assertResponseIsSuccessful();
        self::assertSame(['result' => 'active'], json_decode((string) $this->browser->getResponse()->getContent(), true));
    }

    public function testAnotherAccountsApplePurchaseIsRefused(): void
    {
        $owner = $this->tokenOf(PlayerFixture::PLAYER_PRIVATE);
        $this->apple->answer(StoreSnapshots::make(accountToken: $owner));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('POST', '/native/store/apple/purchases', server: ['HTTP_USER_AGENT' => self::APP_WITH_COMPONENT, 'CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'jws' => $this->pki->jws($this->transactionPayload($owner)),
            'csrfToken' => $this->csrfToken(),
        ]));

        self::assertSame(['result' => 'other_account'], json_decode((string) $this->browser->getResponse()->getContent(), true));
    }

    public function testAnAttachWithoutCsrfOrWithAForgedTransactionIsRefused(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('POST', '/native/store/apple/purchases', server: ['HTTP_USER_AGENT' => self::APP_WITH_COMPONENT, 'CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'jws' => $this->pki->jws($this->transactionPayload(null)),
        ]));
        self::assertResponseStatusCodeSame(400);

        $this->browser->request('POST', '/native/store/apple/purchases', server: ['HTTP_USER_AGENT' => self::APP_WITH_COMPONENT, 'CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'jws' => (new AppStoreTestPki())->jws($this->transactionPayload(null)),
            'csrfToken' => $this->csrfToken(),
        ]));
        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, $this->apple->reads);
    }

    public function testTheAndroidAppAttachesAPurchaseToken(): void
    {
        $this->google->answer(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'google-token-attach', accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR), acknowledged: false));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('POST', '/native/store/google/purchases', server: ['HTTP_USER_AGENT' => self::ANDROID_WITH_COMPONENT, 'CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'purchaseToken' => 'google-token-attach',
            'productId' => 'membership',
            'csrfToken' => $this->csrfToken(),
        ]));

        self::assertSame(['result' => 'active'], json_decode((string) $this->browser->getResponse()->getContent(), true));
        self::assertTrue($this->google->afterRecord[0]->shouldAcknowledge, 'the server acknowledges, never the app');
    }

    public function testAPendingPurchaseAnswersPending(): void
    {
        $this->google->answer(StoreSnapshots::make(state: StoreSubscriptionState::Pending, store: StoreKind::GooglePlay, storeKey: 'google-token-pending', accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR), acknowledged: false));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('POST', '/native/store/google/purchases', server: ['HTTP_USER_AGENT' => self::ANDROID_WITH_COMPONENT, 'CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'purchaseToken' => 'google-token-pending',
            'productId' => 'membership',
            'csrfToken' => $this->csrfToken(),
        ]));

        self::assertSame(['result' => 'pending'], json_decode((string) $this->browser->getResponse()->getContent(), true));
        self::assertFalse($this->google->afterRecord[0]->shouldAcknowledge);
    }

    private function csrfToken(): string
    {
        // The paywall renders it (WP4); here it is put into the signed-in browser's session the way the token manager
        // keeps it (SessionTokenStorage: `_csrf/<id>`)
        $this->browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => self::APP_WITH_COMPONENT]);
        $session = $this->browser->getRequest()->getSession();
        $session->set('_csrf/store_purchase', 'store-purchase-test-token');
        $session->save();

        return 'store-purchase-test-token';
    }

    private function ledgerState(): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne('SELECT state FROM store_subscription LIMIT 1');
    }

    private function tokenOf(string $playerId): string
    {
        $token = StoreAccountToken::forPlayer(Uuid::fromString($playerId))->toString();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET store_account_token = :token WHERE id = :id', ['token' => $token, 'id' => $playerId]);

        return $token;
    }

    private function postAppleNotification(string $notificationId): void
    {
        $this->postApple($this->notificationPayload($notificationId));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function postApple(array $payload): void
    {
        $this->browser->request('POST', '/webhooks/app-store', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'signedPayload' => $this->pki->jws($payload),
        ]));
    }

    private function postGooglePush(string $messageId, string $bearer): void
    {
        $this->browser->request('POST', '/webhooks/google-play', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $bearer], content: (string) json_encode([
            'message' => [
                'data' => base64_encode((string) json_encode([
                    'version' => '1.0',
                    'packageName' => 'com.myspeedpuzzling.app',
                    'eventTimeMillis' => (string) (TestClock::timestamp() * 1000),
                    'subscriptionNotification' => ['version' => '1.0', 'notificationType' => 4, 'purchaseToken' => 'google-token-1'],
                ])),
                'messageId' => $messageId,
            ],
            'subscription' => 'projects/myspeedpuzzling-play/subscriptions/play-rtdn-prod',
        ]));
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function googleToken(array $claims): string
    {
        return MicrosoftIdTokenFactory::idToken($claims + [
            'iss' => 'https://accounts.google.com',
            'aud' => 'https://myspeedpuzzling.com/webhooks/google-play',
            'email' => 'pubsub-push@myspeedpuzzling-play.iam.gserviceaccount.com',
            'email_verified' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function transactionPayload(null|string $token): array
    {
        return array_filter([
            'transactionId' => '2000000000000099',
            'originalTransactionId' => '2000000000000001',
            'bundleId' => 'com.myspeedpuzzling.app',
            'productId' => 'com.myspeedpuzzling.membership.monthly',
            'expiresDate' => (AppStoreTestPki::realTimestamp() + 30 * 86400) * 1000,
            'inAppOwnershipType' => 'PURCHASED',
            'appAccountToken' => $token,
            'environment' => 'Production',
            'signedDate' => AppStoreTestPki::realTimestamp() * 1000,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array{notificationType: string, notificationUUID: string, version: string, signedDate: int, data: array<string, mixed>}
     */
    private function notificationPayload(string $notificationId): array
    {
        return [
            'notificationType' => 'DID_RENEW',
            'notificationUUID' => $notificationId,
            'version' => '2.0',
            'signedDate' => AppStoreTestPki::realTimestamp() * 1000,
            'data' => [
                'appAppleId' => 6700000001,
                'bundleId' => 'com.myspeedpuzzling.app',
                'environment' => 'Production',
                'signedTransactionInfo' => $this->pki->jws($this->transactionPayload(null)),
            ],
        ];
    }
}
