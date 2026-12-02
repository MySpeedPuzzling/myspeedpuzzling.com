<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use SpeedPuzzling\Web\Services\Push\PushCredentials;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Fake APNs, FCM and Google's token endpoint for the push senders (config/services_test.php): every request is recorded
 * and answered with the next queued response - 200 when none is queued; Google's token endpoint always hands out a token.
 * The credentials are keys made for the test run, never real ones. STATIC like the other HTTP mocks: the WebTestCase
 * browser reboots the kernel between requests. Call reset() in setUp().
 */
final class PushHttpMock
{
    /** @var list<array{method: string, url: string, headers: list<string>, body: string}> */
    private static array $requests = [];

    /** @var list<MockResponse> */
    private static array $queued = [];

    private static null|PushCredentials $credentials = null;

    public static function client(): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            $body = $options['body'] ?? '';
            /** @var list<string> $headers */
            $headers = $options['headers'] ?? [];

            if (str_starts_with($url, 'https://oauth2.googleapis.com/')) {
                return new MockResponse((string) json_encode(['access_token' => 'test-access-token', 'expires_in' => 3599]));
            }

            self::$requests[] = [
                'method' => $method,
                'url' => $url,
                'headers' => $headers,
                'body' => is_string($body) ? $body : '',
            ];

            return array_shift(self::$queued) ?? new MockResponse('', ['http_code' => 200]);
        });
    }

    public static function credentials(): PushCredentials
    {
        if (self::$credentials !== null) {
            return self::$credentials;
        }

        $ecKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $rsaKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        assert($ecKey !== false && $rsaKey !== false);
        openssl_pkey_export($ecKey, $ecPem);
        openssl_pkey_export($rsaKey, $rsaPem);
        assert(is_string($ecPem) && is_string($rsaPem));

        return self::$credentials = new PushCredentials(
            apnsKeyId: 'TESTKEY123',
            apnsTeamId: 'TESTTEAM12',
            apnsTopic: 'com.myspeedpuzzling.app',
            apnsPrivateKey: $ecPem,
            fcmServiceAccountJson: (string) json_encode([
                'type' => 'service_account',
                'project_id' => 'msp-test-project',
                'client_email' => 'push@msp-test-project.iam.gserviceaccount.com',
                'private_key' => $rsaPem,
                'token_uri' => 'https://oauth2.googleapis.com/token',
            ]),
        );
    }

    public static function queue(int $status, string $body = ''): void
    {
        self::$queued[] = new MockResponse($body, ['http_code' => $status]);
    }

    /**
     * @return list<array{method: string, url: string, headers: list<string>, body: string}>
     */
    public static function requests(): array
    {
        return self::$requests;
    }

    public static function reset(): void
    {
        self::$requests = [];
        self::$queued = [];
    }
}
