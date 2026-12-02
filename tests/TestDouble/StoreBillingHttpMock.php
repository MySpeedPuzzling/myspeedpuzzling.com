<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Test replacement for `store_billing.http_client` (the App Store Server API, Google's OAuth and Play Developer API):
 * answers what the test queued per "METHOD url-substring", in order, and records every request. Unqueued = 500, so a
 * test never reaches a store. Static, like the other HTTP mocks - the test browser reboots the kernel.
 */
final class StoreBillingHttpMock
{
    /** @var list<array{string, MockResponse}> */
    private static array $answers = [];

    /** @var list<array{method: string, url: string, body: string, headers: array<mixed>}> */
    private static array $requests = [];

    public static function client(): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options): ResponseInterface {
            $body = $options['body'] ?? '';
            self::$requests[] = [
                'method' => $method,
                'url' => $url,
                'body' => is_string($body) ? $body : '',
                'headers' => is_array($options['headers'] ?? null) ? $options['headers'] : [],
            ];

            foreach (self::$answers as $index => [$match, $response]) {
                if (str_contains($method . ' ' . $url, $match)) {
                    array_splice(self::$answers, $index, 1);

                    return $response;
                }
            }

            return new MockResponse('{"error":"not queued"}', ['http_code' => 500]);
        });
    }

    /**
     * @param array<mixed> $json
     */
    public static function queue(string $match, array $json, int $status = 200): void
    {
        self::$answers[] = [$match, new MockResponse((string) json_encode($json), ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']])];
    }

    public static function reset(): void
    {
        self::$answers = [];
        self::$requests = [];
    }

    /**
     * @phpstan-impure
     *
     * @return list<array{method: string, url: string, body: string, headers: array<mixed>}>
     */
    public static function requests(): array
    {
        return self::$requests;
    }
}
