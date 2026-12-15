<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use Imagick;
use ImagickPixel;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Test replacement for PuzzledCoverFetcher's HTTP client (the internal image proxy's renditions): every cover asked for is a
 * small orange PNG, a path containing MISSING is a 404, one containing PLACEHOLDER the dev proxy's "?" picture. Records the requested URLs. Static, like the other HTTP mocks -
 * the test browser reboots the kernel.
 */
final class PuzzledCoversHttpMock
{
    public const string MISSING = 'missing-on-proxy';

    /** The dev proxy's "?" picture for a missing source: a 200 JPEG with `X-Cache-Status: PLACEHOLDER` */
    public const string PLACEHOLDER = 'placeholder-on-proxy';

    /** @var list<string> */
    private static array $urls = [];

    private static bool $down = false;

    public static function client(): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url): ResponseInterface {
            self::$urls[] = $url;

            if (self::$down || str_contains($url, self::MISSING)) {
                return new MockResponse('', ['http_code' => 404]);
            }

            if (str_contains($url, self::PLACEHOLDER)) {
                return new MockResponse(self::png('#888888'), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'image/jpeg', 'X-Cache-Status' => 'PLACEHOLDER']]);
            }

            return new MockResponse(self::png(), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'image/png']]);
        });
    }

    public static function png(string $colour = '#f76b15'): string
    {
        $image = new Imagick();
        $image->newImage(40, 30, new ImagickPixel($colour));
        $image->setImageFormat('png');
        $bytes = $image->getImageBlob();
        $image->clear();

        return $bytes;
    }

    /** Every cover is refused, until reset() */
    public static function setDown(bool $down): void
    {
        self::$down = $down;
    }

    public static function reset(): void
    {
        self::$down = false;
        self::$urls = [];
    }

    /**
     * @phpstan-impure
     *
     * @return list<string>
     */
    public static function urls(): array
    {
        return self::$urls;
    }
}
