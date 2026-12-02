<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling\Apple;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreBillingGateway;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreServerApi;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreSignedDataVerifier;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\StoreBillingHttpMock;
use SpeedPuzzling\Web\Value\MembershipPlan;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreRecordResult;
use SpeedPuzzling\Web\Value\StoreRecordStatus;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * H §11.3 / §12.4: Get All Subscription Statuses → our snapshot, with the signed transaction and renewal info verified,
 * production first and sandbox on 4040010, and Set App Account Token after a restore of a token-less purchase.
 */
final class AppStoreBillingGatewayTest extends TestCase
{
    private const string BUNDLE_ID = 'com.myspeedpuzzling.app';

    private static null|AppStoreTestPki $pki = null;

    protected function setUp(): void
    {
        StoreBillingHttpMock::reset();
    }

    /**
     * @return iterable<string, array{int, StoreSubscriptionState}>
     */
    public static function appleStatuses(): iterable
    {
        yield 'active' => [1, StoreSubscriptionState::Active];
        yield 'expired' => [2, StoreSubscriptionState::Expired];
        yield 'billing retry' => [3, StoreSubscriptionState::BillingRetry];
        yield 'grace' => [4, StoreSubscriptionState::Grace];
        yield 'revoked' => [5, StoreSubscriptionState::Revoked];
    }

    #[DataProvider('appleStatuses')]
    public function testEveryStatusMaps(int $status, StoreSubscriptionState $expected): void
    {
        StoreBillingHttpMock::queue('GET https://api.storekit.apple.com/inApps/v1/subscriptions/2000000000000001', $this->statuses($status));

        $snapshot = $this->gateway()->read('2000000000000001', null);

        self::assertSame($expected, $snapshot->state);
        self::assertSame('2000000000000001', $snapshot->storeKey);
        self::assertSame(MembershipPlan::Yearly, $snapshot->plan);
        self::assertSame(StoreEnvironment::Production, $snapshot->environment);
        self::assertTrue($snapshot->autoRenew);
        self::assertSame('0e6c26c9-8f43-5a6a-a3f2-8f0f6b5b1c11', $snapshot->accountToken);
        self::assertNotNull($snapshot->graceExpiresAt);
        $authorization = array_filter(StoreBillingHttpMock::requests()[0]['headers'], static fn (mixed $header): bool => is_string($header) && str_starts_with($header, 'Authorization: Bearer '));
        self::assertCount(1, $authorization, 'the API JWT is sent');
    }

    public function testASandboxPurchaseIsFoundAfterProductionSaysNotFound(): void
    {
        StoreBillingHttpMock::queue('api.storekit.apple.com/inApps/v1/subscriptions/', ['errorCode' => 4040010, 'errorMessage' => 'Transaction id not found.'], 404);
        StoreBillingHttpMock::queue('api.storekit-sandbox.apple.com/inApps/v1/subscriptions/', $this->statuses(1, 'Sandbox'));

        $snapshot = $this->gateway()->read('2000000000000001', null);

        self::assertSame(StoreEnvironment::Sandbox, $snapshot->environment);
        self::assertCount(2, StoreBillingHttpMock::requests());
    }

    public function testAFreeTrialAndFamilySharing(): void
    {
        StoreBillingHttpMock::queue('/inApps/v1/subscriptions/', $this->statuses(1, transaction: ['offerType' => 1, 'offerDiscountType' => 'FREE_TRIAL', 'inAppOwnershipType' => 'FAMILY_SHARED']));

        $snapshot = $this->gateway()->read('2000000000000001', StoreEnvironment::Production);

        self::assertSame('free_trial', $snapshot->offerPhase);
        self::assertTrue($snapshot->ownedByAnotherAccount);
    }

    public function testAnAnswerSignedByAnotherRootIsNoAnswer(): void
    {
        $other = new AppStoreTestPki();
        StoreBillingHttpMock::queue('/inApps/v1/subscriptions/', $this->statuses(1, pki: $other));

        $this->expectException(StoreApiUnavailable::class);
        $this->gateway()->read('2000000000000001', StoreEnvironment::Production);
    }

    public function testAServerErrorIsNoAnswer(): void
    {
        StoreBillingHttpMock::queue('/inApps/v1/subscriptions/', ['errorCode' => 5000000], 500);

        $this->expectException(StoreApiUnavailable::class);
        $this->gateway()->read('2000000000000001', StoreEnvironment::Production);
    }

    public function testUnconfiguredCredentialsAskNothing(): void
    {
        try {
            $this->gateway(keyId: '')->read('2000000000000001', StoreEnvironment::Production);
            self::fail('Read without credentials');
        } catch (StoreApiUnavailable) {
            self::assertSame([], StoreBillingHttpMock::requests());
        }
    }

    public function testARestoredTokenlessPurchaseGetsThePlayersToken(): void
    {
        StoreBillingHttpMock::queue('/inApps/v1/subscriptions/', $this->statuses(1, transaction: ['appAccountToken' => null]));
        StoreBillingHttpMock::queue('PUT https://api.storekit.apple.com/inApps/v1/transactions/2000000000000001/appAccountToken', []);
        $gateway = $this->gateway();
        $snapshot = $gateway->read('2000000000000001', StoreEnvironment::Production);

        $gateway->afterRecord($snapshot, new StoreRecordResult(StoreRecordStatus::Active, 'row', 'player', null, 'c2b6f0a8-2c1e-5a4b-9d3f-1e2d3c4b5a69'));

        $put = StoreBillingHttpMock::requests()[1];
        self::assertSame('PUT', $put['method']);
        self::assertSame('{"appAccountToken":"c2b6f0a8-2c1e-5a4b-9d3f-1e2d3c4b5a69"}', $put['body']);
    }

    public function testAPurchaseWithATokenIsLeftAlone(): void
    {
        StoreBillingHttpMock::queue('/inApps/v1/subscriptions/', $this->statuses(1));
        $gateway = $this->gateway();
        $snapshot = $gateway->read('2000000000000001', StoreEnvironment::Production);

        $gateway->afterRecord($snapshot, new StoreRecordResult(StoreRecordStatus::Active, 'row', 'player', '0e6c26c9-8f43-5a6a-a3f2-8f0f6b5b1c11', '0e6c26c9-8f43-5a6a-a3f2-8f0f6b5b1c11'));

        self::assertCount(1, StoreBillingHttpMock::requests());
    }

    private function gateway(string $keyId = 'KEYID12345'): AppStoreBillingGateway
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        assert($key instanceof OpenSSLAsymmetricKey);
        openssl_pkey_export($key, $pem);
        assert(is_string($pem));

        $api = new AppStoreServerApi(StoreBillingHttpMock::client(), new ArrayAdapter(), new MockClock(TestClock::now()), new NullLogger(), $keyId, '57246542-96fe-1a63-e053-0824d011072a', $pem, self::BUNDLE_ID);
        $verifier = new AppStoreSignedDataVerifier(self::BUNDLE_ID, '6700000001', new MockClock(TestClock::now()), [self::pki()->rootDer()]);

        return new AppStoreBillingGateway($api, $verifier, new NullLogger());
    }

    private static function pki(): AppStoreTestPki
    {
        return self::$pki ??= new AppStoreTestPki();
    }

    /**
     * @param array<string, mixed> $transaction
     * @return array<string, mixed>
     */
    private function statuses(int $status, string $environment = 'Production', array $transaction = [], null|AppStoreTestPki $pki = null): array
    {
        $pki ??= self::pki();
        $now = AppStoreTestPki::realTimestamp();

        $transactionPayload = array_filter($transaction + [
            'transactionId' => '2000000000000099',
            'originalTransactionId' => '2000000000000001',
            'bundleId' => self::BUNDLE_ID,
            'productId' => 'com.myspeedpuzzling.membership.yearly',
            'purchaseDate' => ($now - 60) * 1000,
            'originalPurchaseDate' => ($now - 400 * 86400) * 1000,
            'expiresDate' => ($now + 30 * 86400) * 1000,
            'inAppOwnershipType' => 'PURCHASED',
            'appAccountToken' => '0e6c26c9-8f43-5a6a-a3f2-8f0f6b5b1c11',
            'environment' => $environment,
            'signedDate' => $now * 1000,
        ], static fn (mixed $value): bool => $value !== null);

        return [
            'environment' => $environment,
            'bundleId' => self::BUNDLE_ID,
            'data' => [[
                'subscriptionGroupIdentifier' => '21000001',
                'lastTransactions' => [[
                    'originalTransactionId' => '2000000000000001',
                    'status' => $status,
                    'signedTransactionInfo' => $pki->jws($transactionPayload),
                    'signedRenewalInfo' => $pki->jws([
                        'originalTransactionId' => '2000000000000001',
                        'autoRenewProductId' => 'com.myspeedpuzzling.membership.yearly',
                        'autoRenewStatus' => 1,
                        'gracePeriodExpiresDate' => ($now + 46 * 86400) * 1000,
                        'environment' => $environment,
                        'signedDate' => $now * 1000,
                    ]),
                ]],
            ]],
        ];
    }
}
