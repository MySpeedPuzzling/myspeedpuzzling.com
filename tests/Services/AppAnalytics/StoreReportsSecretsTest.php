<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\AppAnalytics;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Services\AppAnalytics\AppStoreReports;
use SpeedPuzzling\Web\Services\AppAnalytics\GooglePlayReports;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Sentry shows the arguments of every call in a stack trace: a refused report must not carry our access token there.
 */
final class StoreReportsSecretsTest extends TestCase
{
    private string $ignoreArguments;

    protected function setUp(): void
    {
        $this->ignoreArguments = (string) ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', $this->ignoreArguments);
    }

    public function testARefusalNeverCarriesGooglesToken(): void
    {
        $httpClient = new MockHttpClient(static fn (string $method, string $url): MockResponse => str_contains($url, 'oauth2.googleapis.com')
            ? new MockResponse('{"access_token":"google-token"}')
            : new MockResponse('', ['http_code' => 403]));
        $reports = new GooglePlayReports($httpClient, new MockClock('2027-02-03', 'UTC'), 'bucket', 'com.example.app', (string) json_encode([
            'client_email' => 'play-api@example.com',
            'private_key' => self::privateKey(OPENSSL_KEYTYPE_RSA),
        ]));

        $arguments = self::argumentsOfTheFailure(static fn () => $reports->since(new DateTimeImmutable('2027-02-01')));

        self::assertContains('installs', $arguments, 'The trace has no arguments at all - the test would prove nothing.');
        self::assertNotContains('google-token', $arguments);
    }

    public function testARefusalNeverCarriesApplesToken(): void
    {
        $httpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse('{}', ['http_code' => 403]));
        $reports = new AppStoreReports($httpClient, new MockClock('2027-02-03', 'UTC'), '6700000001', 'KEY', 'issuer', self::privateKey(OPENSSL_KEYTYPE_EC));

        $arguments = self::argumentsOfTheFailure(static fn () => $reports->since(new DateTimeImmutable('2027-02-01')));

        self::assertContains('/v1/apps/6700000001/analyticsReportRequests?limit=50', $arguments, 'The trace has no arguments at all - the test would prove nothing.');
        // A signed token is base64 of {"…
        self::assertSame([], preg_grep('~^eyJ~', $arguments));
    }

    /**
     * @param \Closure(): mixed $read
     *
     * @return list<string>
     */
    private static function argumentsOfTheFailure(\Closure $read): array
    {
        try {
            $read();
        } catch (StoreApiUnavailable $exception) {
            $arguments = [];

            foreach ($exception->getTrace() as $call) {
                $arguments = [...$arguments, ...array_filter($call['args'] ?? [], is_string(...))];
            }

            return array_values($arguments);
        }

        self::fail('The store refused, so the read must fail.');
    }

    private static function privateKey(int $type): string
    {
        $key = openssl_pkey_new(['private_key_type' => $type, 'private_key_bits' => 2048, 'curve_name' => 'prime256v1']);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
        openssl_pkey_export($key, $pem);
        self::assertIsString($pem);

        return $pem;
    }
}
