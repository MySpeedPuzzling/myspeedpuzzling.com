<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling\Apple;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Exceptions\InvalidAppStoreSignedData;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreSignedDataVerifier;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Component\Clock\MockClock;

/**
 * H §12.2 / §18.1: the App Store JWS verifier against a test PKI generated here (the pinned root swapped through the
 * constructor) and against Apple's own library test vectors.
 */
final class AppStoreSignedDataVerifierTest extends TestCase
{
    private const string BUNDLE_ID = 'com.myspeedpuzzling.app';
    private const string APP_APPLE_ID = '6700000001';
    private const string VECTORS = __DIR__ . '/fixtures/apple-library/';

    private static null|AppStoreTestPki $pki = null;

    public function testAValidNotificationIsAccepted(): void
    {
        $notification = $this->verifier()->verifyNotification(self::pki()->jws($this->notificationPayload()));

        self::assertSame('SUBSCRIBED', $notification->type);
        self::assertSame('INITIAL_BUY', $notification->subtype);
        self::assertSame('b1d2c3e4-0000-4000-8000-000000000001', $notification->notificationId);
        self::assertSame(StoreEnvironment::Production, $notification->environment);
        self::assertNotNull($notification->transaction);
        self::assertSame('2000000000000001', $notification->transaction->originalTransactionId);
        self::assertSame('0e6c26c9-8f43-5a6a-a3f2-8f0f6b5b1c11', $notification->transaction->appAccountToken);
    }

    public function testASandboxNotificationNeedsNoAppAppleId(): void
    {
        $payload = $this->notificationPayload(environment: 'Sandbox');
        unset($payload['data']['appAppleId']);

        self::assertSame(StoreEnvironment::Sandbox, $this->verifier()->verifyNotification(self::pki()->jws($payload))->environment);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedEnvironments(): iterable
    {
        yield 'Xcode' => ['Xcode'];
        yield 'LocalTesting' => ['LocalTesting'];
        yield 'missing' => [''];
    }

    #[DataProvider('rejectedEnvironments')]
    public function testXcodeAndUnknownEnvironmentsAreRejected(string $environment): void
    {
        $this->expectException(InvalidAppStoreSignedData::class);
        $this->verifier()->verifyNotification(self::pki()->jws($this->notificationPayload(environment: $environment)));
    }

    public function testProductionWithoutAppAppleIdIsRejected(): void
    {
        $payload = $this->notificationPayload();
        unset($payload['data']['appAppleId']);

        $this->expectRejection('Apple ID', $payload);
    }

    public function testProductionIsRejectedWhileOurAppAppleIdIsNotConfigured(): void
    {
        $this->expectException(InvalidAppStoreSignedData::class);
        $this->verifier(appAppleId: '')->verifyNotification(self::pki()->jws($this->notificationPayload()));
    }

    public function testAnotherBundleIsRejected(): void
    {
        $payload = $this->notificationPayload();
        $payload['data']['bundleId'] = 'com.example.other';

        try {
            $this->verifier()->verifyNotification(self::pki()->jws($payload));
            self::fail('Accepted another app');
        } catch (InvalidAppStoreSignedData $exception) {
            self::assertTrue($exception->wrongApp);
        }
    }

    public function testAnEmptyBundleConfigurationRejectsEverything(): void
    {
        $this->expectException(InvalidAppStoreSignedData::class);
        $this->verifier(bundleId: '')->verifyNotification(self::pki()->jws($this->notificationPayload()));
    }

    public function testAWrongRootIsRejected(): void
    {
        $this->expectException(InvalidAppStoreSignedData::class);
        $this->expectExceptionMessage('trusted Apple root');
        $this->verifier(roots: [(new AppStoreTestPki())->rootDer()])->verifyNotification(self::pki()->jws($this->notificationPayload()));
    }

    public function testTheTrustedRootAppendedToAnotherChainIsNoTrust(): void
    {
        // x5c[2] is never trusted: another PKI's leaf and intermediate with our root appended stay rejected
        $other = new AppStoreTestPki();
        $x5c = [
            base64_encode(AppStoreTestPki::der($other->leaf)),
            base64_encode(AppStoreTestPki::der($other->intermediate)),
            base64_encode(self::pki()->rootDer()),
        ];

        $this->expectException(InvalidAppStoreSignedData::class);
        $this->expectExceptionMessage('trusted Apple root');
        $this->verifier()->verifyNotification($other->jws($this->notificationPayload(), $x5c));
    }

    public function testTheProductionVerifierTrustsOnlyApple(): void
    {
        $verifier = new AppStoreSignedDataVerifier(self::BUNDLE_ID, self::APP_APPLE_ID, new MockClock(TestClock::now()));

        $this->expectException(InvalidAppStoreSignedData::class);
        $this->expectExceptionMessage('trusted Apple root');
        $verifier->verifyNotification(self::pki()->jws($this->notificationPayload()));
    }

    public function testAnIntermediateWithoutApplesOidIsRejected(): void
    {
        $pki = new AppStoreTestPki(intermediateExtensions: 'v3_intermediate_without_oid');

        $this->expectException(InvalidAppStoreSignedData::class);
        $this->expectExceptionMessage('intermediate lacks');
        $this->verifier(roots: [$pki->rootDer()])->verifyNotification($pki->jws($this->notificationPayload()));
    }

    public function testAnIntermediateThatIsNoCaIsRejected(): void
    {
        $pki = new AppStoreTestPki(intermediateExtensions: 'v3_intermediate_not_ca');

        $this->expectException(InvalidAppStoreSignedData::class);
        $this->verifier(roots: [$pki->rootDer()])->verifyNotification($pki->jws($this->notificationPayload()));
    }

    public function testALeafWithoutApplesOidIsRejected(): void
    {
        $pki = new AppStoreTestPki(leafExtensions: 'v3_leaf_without_oid');

        $this->expectException(InvalidAppStoreSignedData::class);
        $this->expectExceptionMessage('leaf lacks');
        $this->verifier(roots: [$pki->rootDer()])->verifyNotification($pki->jws($this->notificationPayload()));
    }

    public function testALeafOnAnotherCurveIsRejected(): void
    {
        $pki = new AppStoreTestPki(leafCurve: 'secp384r1');

        $this->expectException(InvalidAppStoreSignedData::class);
        $this->verifier(roots: [$pki->rootDer()])->verifyNotification($pki->jws($this->notificationPayload(), algorithm: 'ES384'));
    }

    public function testTwoCertificatesAreRejected(): void
    {
        $pki = self::pki();
        $x5c = [base64_encode(AppStoreTestPki::der($pki->leaf)), base64_encode($pki->rootDer())];

        $this->expectRejection('exactly 3', $this->notificationPayload(), $x5c);
    }

    public function testFourCertificatesAreRejected(): void
    {
        $pki = self::pki();
        $x5c = [
            base64_encode(AppStoreTestPki::der($pki->leaf)),
            base64_encode(AppStoreTestPki::der($pki->intermediate)),
            base64_encode(AppStoreTestPki::der($pki->intermediate)),
            base64_encode($pki->rootDer()),
        ];

        $this->expectRejection('exactly 3', $this->notificationPayload(), $x5c);
    }

    public function testASwappedChainIsRejected(): void
    {
        $pki = self::pki();
        $x5c = [
            base64_encode(AppStoreTestPki::der($pki->intermediate)),
            base64_encode(AppStoreTestPki::der($pki->leaf)),
            base64_encode($pki->rootDer()),
        ];

        $this->expectException(InvalidAppStoreSignedData::class);
        $this->verifier()->verifyNotification($pki->jws($this->notificationPayload(), $x5c));
    }

    public function testAnAlgorithmOtherThanEs256IsRejected(): void
    {
        $jws = self::pki()->jws($this->notificationPayload());
        [, $payload, $signature] = explode('.', $jws);
        $header = rtrim(strtr(base64_encode((string) json_encode(['alg' => 'none', 'x5c' => []])), '+/', '-_'), '=');

        $this->expectException(InvalidAppStoreSignedData::class);
        $this->expectExceptionMessage('ES256');
        $this->verifier()->verifyNotification($header . '.' . $payload . '.' . $signature);
    }

    public function testALeafExpiredAtTheSigningDateIsRejected(): void
    {
        $pki = new AppStoreTestPki(leafDays: 1);

        $this->expectException(InvalidAppStoreSignedData::class);
        $this->expectExceptionMessage('signing date');
        $this->verifier(roots: [$pki->rootDer()])->verifyNotification($pki->jws($this->notificationPayload(signedAt: AppStoreTestPki::realTimestamp() + 3 * 86400)));
    }

    public function testASigningDateBeforeTheLeafWasIssuedIsRejected(): void
    {
        $this->expectRejection('signing date', $this->notificationPayload(signedAt: AppStoreTestPki::realTimestamp() - 30 * 86400));
    }

    public function testATamperedPayloadIsRejected(): void
    {
        $jws = self::pki()->jws($this->notificationPayload());
        [$header, , $signature] = explode('.', $jws);
        $forged = $this->notificationPayload();
        $forged['notificationType'] = 'REFUND_REVERSED';
        $payload = rtrim(strtr(base64_encode((string) json_encode($forged)), '+/', '-_'), '=');

        $this->expectException(InvalidAppStoreSignedData::class);
        $this->expectExceptionMessage('Signature');
        $this->verifier()->verifyNotification($header . '.' . $payload . '.' . $signature);
    }

    public function testATamperedNestedTransactionIsRejected(): void
    {
        $payload = $this->notificationPayload();
        $signedTransaction = $payload['data']['signedTransactionInfo'];
        self::assertIsString($signedTransaction);
        $transaction = explode('.', $signedTransaction);
        $transaction[1] = rtrim(strtr(base64_encode((string) json_encode(['bundleId' => self::BUNDLE_ID, 'environment' => 'Production', 'transactionId' => '1', 'originalTransactionId' => '1', 'productId' => 'x', 'signedDate' => AppStoreTestPki::realTimestamp() * 1000])), '+/', '-_'), '=');
        $payload['data']['signedTransactionInfo'] = implode('.', $transaction);

        $this->expectRejection('Signature', $payload);
    }

    public function testATransactionPostedByTheAppIsVerified(): void
    {
        $transaction = $this->verifier()->verifyTransaction(self::pki()->jws($this->transactionPayload()));

        self::assertSame('2000000000000001', $transaction->originalTransactionId);
        self::assertSame('com.myspeedpuzzling.membership.monthly', $transaction->productId);
        self::assertSame(StoreEnvironment::Production, $transaction->environment);
        self::assertFalse($transaction->isFreeTrialOffer);
    }

    public function testATransactionOfAnotherBundleIsRejected(): void
    {
        $this->expectException(InvalidAppStoreSignedData::class);
        $this->verifier()->verifyTransaction(self::pki()->jws(['bundleId' => 'com.other'] + $this->transactionPayload()));
    }

    public function testNotAJwsIsRejected(): void
    {
        $this->expectException(InvalidAppStoreSignedData::class);
        $this->verifier()->verifyNotification('not-a-jws');
    }

    public function testTheCommittedRootIsApplesG3(): void
    {
        // https://www.apple.com/certificateauthority/AppleRootCA-G3.cer, checked against H §12.2 on 2026-12-02
        self::assertSame(
            '63343abfb89a6a03ebb57e9b3f5fa7be7c4f5c756f3017b3a8c488c3653e9179',
            hash_file('sha256', AppStoreSignedDataVerifier::ROOT_CERTIFICATE_PATH),
        );
    }

    public function testApplesTestNotificationVectorIsAccepted(): void
    {
        $notification = $this->appleVectorVerifier()->verifyNotification($this->vector('testNotification'));

        self::assertSame('TEST', $notification->type);
        self::assertSame('9ad56bd2-0bc6-42e0-af24-fd996d87a1e6', $notification->notificationId);
        self::assertSame(StoreEnvironment::Sandbox, $notification->environment);
    }

    public function testApplesRenewalInfoVectorIsAccepted(): void
    {
        self::assertSame('Sandbox', $this->appleVectorVerifier()->verifyRenewalInfo($this->vector('renewalInfo'))['environment']);
    }

    public function testApplesTransactionVectorPassesTheSignatureChecks(): void
    {
        // Apple's vector carries no transaction ids - the signature and chain passed when that is all that fails
        $this->expectException(InvalidAppStoreSignedData::class);
        $this->expectExceptionMessage('lacks its ids');
        $this->appleVectorVerifier()->verifyTransaction($this->vector('transactionInfo'));
    }

    public function testApplesWrongBundleVectorIsRejected(): void
    {
        $this->expectException(InvalidAppStoreSignedData::class);
        $this->appleVectorVerifier()->verifyNotification($this->vector('wrongBundleId'));
    }

    public function testApplesMissingX5cVectorIsRejected(): void
    {
        $this->expectException(InvalidAppStoreSignedData::class);
        $this->appleVectorVerifier()->verifyNotification($this->vector('missingX5CHeaderClaim'));
    }

    public function testApplesTestVectorsAreNotTrustedInProduction(): void
    {
        $this->expectException(InvalidAppStoreSignedData::class);
        (new AppStoreSignedDataVerifier('com.example', '1234', new MockClock('2026-10-14')))->verifyNotification($this->vector('testNotification'));
    }

    /**
     * @param array<string, mixed> $payload
     * @param null|list<string> $x5c
     */
    private function expectRejection(string $message, array $payload, null|array $x5c = null): void
    {
        $this->expectException(InvalidAppStoreSignedData::class);
        $this->expectExceptionMessage($message);
        $this->verifier()->verifyNotification(self::pki()->jws($payload, $x5c));
    }

    /**
     * @param null|list<string> $roots
     */
    private function verifier(null|array $roots = null, string $bundleId = self::BUNDLE_ID, string $appAppleId = self::APP_APPLE_ID): AppStoreSignedDataVerifier
    {
        return new AppStoreSignedDataVerifier($bundleId, $appAppleId, new MockClock(TestClock::now()), $roots ?? [self::pki()->rootDer()]);
    }

    private function appleVectorVerifier(): AppStoreSignedDataVerifier
    {
        // The vectors were signed in 2023 (certificates valid to 2033); the one without signedDate is judged at "now"
        return new AppStoreSignedDataVerifier('com.example', '1234', new MockClock('2026-10-14'), [(string) file_get_contents(self::VECTORS . 'testCA.der')]);
    }

    private function vector(string $name): string
    {
        return trim((string) file_get_contents(self::VECTORS . $name));
    }

    private static function pki(): AppStoreTestPki
    {
        return self::$pki ??= new AppStoreTestPki();
    }

    /**
     * @return array<string, mixed>
     */
    private function transactionPayload(string $environment = 'Production'): array
    {
        return [
            'transactionId' => '2000000000000099',
            'originalTransactionId' => '2000000000000001',
            'bundleId' => self::BUNDLE_ID,
            'productId' => 'com.myspeedpuzzling.membership.monthly',
            'purchaseDate' => (AppStoreTestPki::realTimestamp() - 60) * 1000,
            'originalPurchaseDate' => (AppStoreTestPki::realTimestamp() - 60) * 1000,
            'expiresDate' => (AppStoreTestPki::realTimestamp() + 30 * 86400) * 1000,
            'type' => 'Auto-Renewable Subscription',
            'inAppOwnershipType' => 'PURCHASED',
            'appAccountToken' => '0e6c26c9-8f43-5a6a-a3f2-8f0f6b5b1c11',
            'environment' => $environment,
            'signedDate' => AppStoreTestPki::realTimestamp() * 1000,
        ];
    }

    /**
     * @return array{data: array<string, mixed>, notificationType: string, subtype: string, notificationUUID: string, signedDate: int, version: string}
     */
    private function notificationPayload(string $environment = 'Production', null|int $signedAt = null): array
    {
        return [
            'notificationType' => 'SUBSCRIBED',
            'subtype' => 'INITIAL_BUY',
            'notificationUUID' => 'b1d2c3e4-0000-4000-8000-000000000001',
            'version' => '2.0',
            'signedDate' => ($signedAt ?? AppStoreTestPki::realTimestamp()) * 1000,
            'data' => [
                'appAppleId' => (int) self::APP_APPLE_ID,
                'bundleId' => self::BUNDLE_ID,
                'environment' => $environment,
                'status' => 1,
                'signedTransactionInfo' => self::pki()->jws($this->transactionPayload($environment === '' ? 'Production' : $environment)),
            ],
        ];
    }
}
