<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Test replacement for `youtube_oembed.http_client` (YouTube's oEmbed, YoutubeOembed): every video answers 200 unless a
 * test gave its id another status (answerWith()) or YouTube is down (DOWN = no answer). Records every requested URL.
 * Static, like TurnstileHttpMock - the test browser reboots the kernel.
 */
final class YoutubeOembedHttpMock
{
    public const int DOWN = 0;

    /** @var array<string, int> */
    private static array $statuses = [];

    /** @var list<array{method: string, url: string, headers: list<string>, body: string}> */
    private static array $requests = [];

    public static function client(): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options): ResponseInterface {
            /** @var list<string> $headers */
            $headers = is_array($options['headers'] ?? null) ? array_values(array_filter($options['headers'], is_string(...))) : [];
            self::$requests[] = [
                'method' => $method,
                'url' => $url,
                'headers' => $headers,
                'body' => is_string($options['body'] ?? null) ? $options['body'] : '',
            ];

            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $watchUrl = is_string($query['url'] ?? null) ? $query['url'] : '';
            parse_str((string) parse_url($watchUrl, PHP_URL_QUERY), $watch);
            $status = self::$statuses[is_string($watch['v'] ?? null) ? $watch['v'] : ''] ?? 200;

            if ($status === self::DOWN) {
                return new MockResponse('', ['error' => 'Connection timed out']);
            }

            return new MockResponse($status === 200 ? '{"type":"video","provider_name":"YouTube"}' : 'Unauthorized', [
                'http_code' => $status,
                'response_headers' => ['content-type' => $status === 200 ? 'application/json' : 'text/html'],
            ]);
        });
    }

    public static function answerWith(string $videoId, int $status): void
    {
        self::$statuses[$videoId] = $status;
    }

    public static function reset(): void
    {
        self::$statuses = [];
        self::$requests = [];
    }

    /**
     * @phpstan-impure
     *
     * @return list<array{method: string, url: string, headers: list<string>, body: string}>
     */
    public static function requests(): array
    {
        return self::$requests;
    }
}
