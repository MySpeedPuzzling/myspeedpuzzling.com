<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling\Google;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Exceptions\InvalidGooglePlayPush;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Services\StoreBilling\Google\GooglePlayBillingGateway;
use SpeedPuzzling\Web\Services\StoreBilling\Google\GooglePlayNotification;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\MembershipPlan;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreNotificationAction;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;

/**
 * H §11.4 / §18.1: `subscriptionsv2` answers → our snapshot, and every RTDN type → our action.
 */
final class GooglePlayBillingGatewayTest extends TestCase
{
    private const string TOKEN = 'google-purchase-token-1';

    /**
     * @return iterable<string, array{string, DateTimeImmutable, StoreSubscriptionState, bool}>
     */
    public static function states(): iterable
    {
        yield 'pending' => ['SUBSCRIPTION_STATE_PENDING', TestClock::now()->modify('+30 days'), StoreSubscriptionState::Pending, true];
        yield 'active' => ['SUBSCRIPTION_STATE_ACTIVE', TestClock::now()->modify('+30 days'), StoreSubscriptionState::Active, true];
        yield 'grace' => ['SUBSCRIPTION_STATE_IN_GRACE_PERIOD', TestClock::now()->modify('+3 days'), StoreSubscriptionState::Grace, true];
        yield 'on hold' => ['SUBSCRIPTION_STATE_ON_HOLD', TestClock::now()->modify('-3 days'), StoreSubscriptionState::BillingRetry, true];
        yield 'paused' => ['SUBSCRIPTION_STATE_PAUSED', TestClock::now()->modify('-3 days'), StoreSubscriptionState::Paused, true];
        yield 'cancelled, period running' => ['SUBSCRIPTION_STATE_CANCELED', TestClock::now()->modify('+10 days'), StoreSubscriptionState::Active, false];
        yield 'cancelled, period over' => ['SUBSCRIPTION_STATE_CANCELED', TestClock::now()->modify('-1 day'), StoreSubscriptionState::Expired, false];
        yield 'expired' => ['SUBSCRIPTION_STATE_EXPIRED', TestClock::now()->modify('-1 day'), StoreSubscriptionState::Expired, true];
        yield 'pending purchase cancelled' => ['SUBSCRIPTION_STATE_PENDING_PURCHASE_CANCELED', TestClock::now()->modify('+30 days'), StoreSubscriptionState::Expired, true];
    }

    #[DataProvider('states')]
    public function testEveryStateMaps(string $googleState, DateTimeImmutable $expiry, StoreSubscriptionState $expected, bool $autoRenew): void
    {
        $snapshot = GooglePlayBillingGateway::snapshot(self::TOKEN, $this->purchase($googleState, $expiry), TestClock::now());

        self::assertSame($expected, $snapshot->state);
        self::assertSame($autoRenew, $snapshot->autoRenew);
        self::assertEquals($expiry, $snapshot->expiresAt);
    }

    public function testTheMappingFields(): void
    {
        $purchase = $this->purchase('SUBSCRIPTION_STATE_ACTIVE', TestClock::now()->modify('+30 days'));
        $purchase['linkedPurchaseToken'] = 'older-token';
        $purchase['testPurchase'] = [];
        $purchase['acknowledgementState'] = 'ACKNOWLEDGEMENT_STATE_PENDING';
        $purchase['externalAccountIdentifiers'] = ['obfuscatedExternalAccountId' => '0E6C26C9-8F43-5A6A-A3F2-8F0F6B5B1C11'];
        $purchase['outOfAppPurchaseContext'] = ['expiredExternalAccountIdentifiers' => ['obfuscatedExternalAccountId' => '7d1a6a52-0f6e-5f53-9f7e-1d2c3b4a5f60'], 'expiredPurchaseToken' => 'expired-token'];

        $snapshot = GooglePlayBillingGateway::snapshot(self::TOKEN, $purchase, TestClock::now());

        self::assertSame('older-token', $snapshot->linkedStoreKey);
        self::assertSame(StoreEnvironment::Sandbox, $snapshot->environment, 'testPurchase = a license tester');
        self::assertFalse($snapshot->acknowledged);
        self::assertSame('0e6c26c9-8f43-5a6a-a3f2-8f0f6b5b1c11', $snapshot->accountToken);
        self::assertSame(['7d1a6a52-0f6e-5f53-9f7e-1d2c3b4a5f60'], $snapshot->expiredAccountTokens);
        self::assertSame(MembershipPlan::Monthly, $snapshot->plan);
        self::assertSame('membership', $snapshot->productId);
        self::assertSame('GPA.1111-2222-3333-44444', $snapshot->latestTransactionId);
    }

    public function testAProductionAcknowledgedPurchase(): void
    {
        $snapshot = GooglePlayBillingGateway::snapshot(self::TOKEN, $this->purchase('SUBSCRIPTION_STATE_ACTIVE', TestClock::now()->modify('+30 days')), TestClock::now());

        self::assertSame(StoreEnvironment::Production, $snapshot->environment);
        self::assertTrue($snapshot->acknowledged);
        self::assertNull($snapshot->accountToken);
        self::assertNull($snapshot->offerPhase);
    }

    public function testAFreeTrialPhase(): void
    {
        $purchase = $this->purchase('SUBSCRIPTION_STATE_ACTIVE', TestClock::now()->modify('+7 days'), ['offerPhase' => ['freeTrial' => new \stdClass()]]);

        $snapshot = GooglePlayBillingGateway::snapshot(self::TOKEN, $purchase, TestClock::now());

        self::assertSame('free_trial', $snapshot->offerPhase);
        self::assertEquals(TestClock::now()->modify('+7 days'), $snapshot->offerEndsAt);
    }

    public function testFractionsOfSecondsAreDropped(): void
    {
        $purchase = $this->purchase('SUBSCRIPTION_STATE_ACTIVE', TestClock::now()->modify('+30 days'), ['expiryTime' => '2026-11-13T12:00:00.734Z']);

        self::assertSame('2026-11-13 12:00:00.000000', GooglePlayBillingGateway::snapshot(self::TOKEN, $purchase, TestClock::now())->expiresAt?->format('Y-m-d H:i:s.u'));
    }

    public function testAnUnknownStateIsNoAnswer(): void
    {
        $this->expectException(StoreApiUnavailable::class);
        GooglePlayBillingGateway::snapshot(self::TOKEN, $this->purchase('SUBSCRIPTION_STATE_UNSPECIFIED', TestClock::now()->modify('+1 day')), TestClock::now());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, StoreNotificationAction, bool}>
     */
    public static function notifications(): iterable
    {
        foreach (GooglePlayNotification::SUBSCRIPTION_TYPES as $number => $name) {
            yield $name => [['subscriptionNotification' => ['version' => '1.0', 'notificationType' => $number, 'purchaseToken' => self::TOKEN]], $name, StoreNotificationAction::Sync, $number === 12];
        }

        yield 'unknown type number' => [['subscriptionNotification' => ['notificationType' => 99, 'purchaseToken' => self::TOKEN]], 'SUBSCRIPTION_TYPE_99', StoreNotificationAction::Sync, false];
        yield 'voided purchase' => [['voidedPurchaseNotification' => ['purchaseToken' => self::TOKEN, 'orderId' => 'GPA.1', 'refundType' => 1]], 'voidedPurchaseNotification', StoreNotificationAction::Sync, true];
        yield 'test' => [['testNotification' => ['version' => '1.0']], 'testNotification', StoreNotificationAction::Test, false];
        yield 'pending refund review' => [['pendingRefundReviewNotification' => ['purchaseToken' => self::TOKEN]], 'pendingRefundReviewNotification', StoreNotificationAction::Warn, false];
        yield 'one-time product' => [['oneTimeProductNotification' => ['sku' => 'x']], 'oneTimeProductNotification', StoreNotificationAction::Warn, false];
        yield 'something new' => [['brandNewNotification' => []], 'unknown', StoreNotificationAction::Ignore, false];
    }

    /**
     * @param array<string, mixed> $developerNotification
     */
    #[DataProvider('notifications')]
    public function testEveryNotificationTypeMaps(array $developerNotification, string $type, StoreNotificationAction $action, bool $revokes): void
    {
        $notification = GooglePlayNotification::fromPushBody($this->pushBody($developerNotification), 'com.myspeedpuzzling.app', '');

        self::assertSame($type, $notification->type);
        self::assertSame($action, $notification->action);
        self::assertSame('pubsub-message-1', $notification->messageId);
        self::assertEquals(TestClock::now(), $notification->eventAt);
        self::assertSame($revokes, $notification->revokedAt !== null);
    }

    public function testANotificationOfAnotherAppIsRejected(): void
    {
        $this->expectException(InvalidGooglePlayPush::class);
        GooglePlayNotification::fromPushBody($this->pushBody(['testNotification' => []], 'com.other.app'), 'com.myspeedpuzzling.app', '');
    }

    public function testAnotherPubSubSubscriptionIsRejectedWhenOneIsConfigured(): void
    {
        $this->expectException(InvalidGooglePlayPush::class);
        GooglePlayNotification::fromPushBody($this->pushBody(['testNotification' => []]), 'com.myspeedpuzzling.app', 'projects/myspeedpuzzling-play/subscriptions/play-rtdn-prod');
    }

    public function testAnEmptyPackageConfigurationRejectsEverything(): void
    {
        $this->expectException(InvalidGooglePlayPush::class);
        GooglePlayNotification::fromPushBody($this->pushBody(['testNotification' => []]), '', '');
    }

    /**
     * @param array<string, mixed> $developerNotification
     */
    private function pushBody(array $developerNotification, string $packageName = 'com.myspeedpuzzling.app'): string
    {
        return (string) json_encode([
            'message' => [
                'data' => base64_encode((string) json_encode(['version' => '1.0', 'packageName' => $packageName, 'eventTimeMillis' => (string) (TestClock::timestamp() * 1000)] + $developerNotification)),
                'messageId' => 'pubsub-message-1',
                'publishTime' => '2026-10-14T12:00:00Z',
            ],
            'subscription' => 'projects/myspeedpuzzling-play/subscriptions/some-other',
        ]);
    }

    /**
     * @param array<string, mixed> $lineItem
     * @return array<string, mixed>
     */
    private function purchase(string $state, DateTimeImmutable $expiry, array $lineItem = []): array
    {
        return [
            'kind' => 'androidpublisher#subscriptionPurchaseV2',
            'regionCode' => 'CZ',
            'startTime' => TestClock::now()->modify('-1 day')->format('Y-m-d\TH:i:s\Z'),
            'subscriptionState' => $state,
            'latestOrderId' => 'GPA.1111-2222-3333-44444',
            'acknowledgementState' => 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED',
            'lineItems' => [$lineItem + [
                'productId' => 'membership',
                'expiryTime' => $expiry->format('Y-m-d\TH:i:s\Z'),
                'autoRenewingPlan' => ['autoRenewEnabled' => true],
                'offerDetails' => ['basePlanId' => 'monthly', 'offerTags' => []],
                'latestSuccessfulOrderId' => 'GPA.1111-2222-3333-44444',
            ]],
        ];
    }
}
