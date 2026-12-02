<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling\Google;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Services\StoreBilling\Google\GooglePlayDeveloperApi;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\MicrosoftIdTokenFactory;
use SpeedPuzzling\Web\Tests\TestDouble\StoreBillingHttpMock;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class GooglePlayDeveloperApiTest extends TestCase
{
    protected function setUp(): void
    {
        StoreBillingHttpMock::reset();
    }

    public function testTheServiceAccountTokenIsExchangedOnceAndSent(): void
    {
        StoreBillingHttpMock::queue('POST https://oauth2.googleapis.com/token', ['access_token' => 'ya29.test', 'expires_in' => 3599]);
        StoreBillingHttpMock::queue('GET https://androidpublisher.googleapis.com/androidpublisher/v3/applications/com.myspeedpuzzling.app/purchases/subscriptionsv2/tokens/tok', ['subscriptionState' => 'SUBSCRIPTION_STATE_ACTIVE']);
        StoreBillingHttpMock::queue('purchases/subscriptions/membership/tokens/tok:acknowledge', []);

        $api = $this->api();
        self::assertSame(['subscriptionState' => 'SUBSCRIPTION_STATE_ACTIVE'], $api->subscription('tok'));
        $api->acknowledge('membership', 'tok');

        $requests = StoreBillingHttpMock::requests();
        self::assertCount(3, $requests, 'one token exchange for both calls');
        self::assertStringContainsString('grant_type=urn%3Aietf%3Aparams%3Aoauth%3Agrant-type%3Ajwt-bearer', $requests[0]['body']);
        self::assertContains('Authorization: Bearer ya29.test', $requests[1]['headers']);
    }

    public function testRevokeAsksForAFullRefundAndCancelStopsPayments(): void
    {
        StoreBillingHttpMock::queue('oauth2.googleapis.com/token', ['access_token' => 'ya29.test', 'expires_in' => 3599]);
        StoreBillingHttpMock::queue('subscriptionsv2/tokens/tok:revoke', []);
        StoreBillingHttpMock::queue('subscriptionsv2/tokens/tok:cancel', []);

        $api = $this->api();
        $api->revokeWithFullRefund('tok');
        $api->cancel('tok');

        $requests = StoreBillingHttpMock::requests();
        self::assertSame('{"revocationContext":{"fullRefund":{}}}', $requests[1]['body']);
        self::assertSame('{"cancellationContext":{"cancellationType":"DEVELOPER_REQUESTED_STOP_PAYMENTS"}}', $requests[2]['body']);
    }

    public function testAServerErrorIsNoAnswer(): void
    {
        StoreBillingHttpMock::queue('oauth2.googleapis.com/token', ['access_token' => 'ya29.test', 'expires_in' => 3599]);
        StoreBillingHttpMock::queue('subscriptionsv2/tokens/tok', ['error' => ['code' => 503]], 503);

        $this->expectException(StoreApiUnavailable::class);
        $this->api()->subscription('tok');
    }

    public function testMissingCredentialsFailEveryCall(): void
    {
        $this->expectException(StoreApiUnavailable::class);
        $this->api(serviceAccountJson: '')->subscription('tok');
        self::assertSame([], StoreBillingHttpMock::requests());
    }

    private function api(null|string $serviceAccountJson = null): GooglePlayDeveloperApi
    {
        return new GooglePlayDeveloperApi(
            StoreBillingHttpMock::client(),
            new ArrayAdapter(),
            new MockClock(TestClock::now()),
            new NullLogger(),
            'com.myspeedpuzzling.app',
            $serviceAccountJson ?? (string) json_encode([
                'type' => 'service_account',
                'client_email' => 'play-api@myspeedpuzzling-play.iam.gserviceaccount.com',
                'private_key' => MicrosoftIdTokenFactory::privateKeyPem(),
                'token_uri' => 'https://oauth2.googleapis.com/token',
            ]),
        );
    }
}
