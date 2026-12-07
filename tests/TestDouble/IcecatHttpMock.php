<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Open Icecat in the test suite (IcecatLookup's HTTP client, config/services_test.php): every request is recorded and
 * answered with the next queued response - "not known" (404) when none is queued. No test asks the real service.
 * STATIC on purpose, like OnlineCvHttpMock: the WebTestCase browser reboots the kernel between requests. Call reset()
 * in setUp().
 */
final class IcecatHttpMock
{
    /** @var list<string> */
    private static array $requests = [];

    /** @var list<MockResponse> */
    private static array $queued = [];

    public static function client(): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url): MockResponse {
            self::$requests[] = $url;

            return array_shift(self::$queued) ?? new MockResponse('{"StatusCode":4,"Code":404,"Message":"The GTIN can not be found"}', ['http_code' => 404]);
        });
    }

    /**
     * Open Icecat's answer for a puzzle
     */
    public static function product(string $brand, string $productName, null|int $pieces, null|string $brandPartCode): MockResponse
    {
        $features = [['Feature' => ['Name' => ['Value' => 'Product type']], 'PresentationValue' => 'Jigsaw puzzle']];

        if ($pieces !== null) {
            $features[] = ['Feature' => ['Name' => ['Value' => 'Number of puzzle pieces']], 'PresentationValue' => $pieces . ' pc(s)'];
        }

        return new MockResponse((string) json_encode([
            'msg' => 'OK',
            'data' => [
                'GeneralInfo' => [
                    'Title' => "{$brand} {$productName} Jigsaw puzzle",
                    'ProductName' => $productName,
                    'Brand' => $brand,
                    'BrandPartCode' => $brandPartCode,
                ],
                'FeaturesGroups' => [['Features' => $features]],
            ],
        ]), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
    }

    public static function queue(MockResponse $response): void
    {
        self::$queued[] = $response;
    }

    /**
     * @return list<string>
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
