<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Puzzle covers for the server-drawn Puzzled pictures - the share cards (PuzzledCards) and the colour mosaic
 * (PuzzledMosaic): the internal image proxy's renditions (the ones the site shows, usually cached there), all asked at
 * once and read as they arrive. The client (`puzzled_covers.http_client`) keeps CONCURRENT connections to the proxy, so
 * up to that many covers wait together, not one after another. A cover that cannot be had - an error, too slow, not a
 * picture, the dev proxy's "?" placeholder - is null in its place and never an exception.
 */
readonly final class PuzzledCoverFetcher
{
    /** Connections to the image proxy at once (the client's per-host limit) */
    public const int CONCURRENT = 16;

    /** A body smaller than this is no cover */
    private const int MIN_BYTES = 100;

    public function __construct(
        private HttpClientInterface $httpClient,
        private string $nginxProxyInternalUrl,
    ) {
    }

    /**
     * The covers' bytes in the order of $paths (null: no path, or not fetched) and why the missing ones are missing, by
     * their index. $maxSeconds bounds each request - and so the whole call while there are at most CONCURRENT covers.
     * When the first CONCURRENT answers all failed, the proxy is down and the rest is cancelled (one timeout, not one
     * per cover).
     *
     * @param list<null|string> $paths
     * @return array{covers: list<null|string>, failures: array<int, string|ExceptionInterface>}
     */
    public function fetch(array $paths, string $preset, float $maxSeconds): array
    {
        $covers = array_fill(0, count($paths), null);
        $failures = [];
        $responses = [];

        foreach ($paths as $index => $path) {
            if ($path === null) {
                continue;
            }

            try {
                $responses[$index] = $this->httpClient->request('GET', sprintf('%s/preset:%s/plain/%s', rtrim($this->nginxProxyInternalUrl, '/'), $preset, ltrim($path, '/')), [
                    'headers' => ['Accept' => 'image/webp,image/jpeg'],
                    'max_duration' => $maxSeconds,
                    'user_data' => $index,
                ]);
            } catch (ExceptionInterface $exception) {
                $failures[$index] = $exception;
            }
        }

        $answered = 0;
        $failed = 0;
        $done = [];

        try {
            foreach ($this->httpClient->stream($responses, $maxSeconds) as $response => $chunk) {
                $index = $response->getInfo('user_data');
                assert(is_int($index));

                if (isset($done[$index])) {
                    continue;
                }

                $failure = null;

                try {
                    if ($chunk->isTimeout()) {
                        $failure = sprintf('No answer within %s s', $maxSeconds);
                    } elseif ($chunk->isFirst()) {
                        $failure = self::whyNoCover($response);

                        if ($failure === null) {
                            continue;
                        }
                    } elseif ($chunk->isLast()) {
                        $bytes = $response->getContent(false);

                        if (strlen($bytes) >= self::MIN_BYTES) {
                            $covers[$index] = $bytes;
                        } else {
                            $failure = 'The answer is too small to be a picture';
                        }
                    } else {
                        continue;
                    }
                } catch (ExceptionInterface $exception) {
                    // A body that stops arriving half-way throws the client's own exception here (Sentry WEB-J6)
                    $failure = $exception;
                }

                $done[$index] = true;
                $answered++;

                if ($failure !== null) {
                    $response->cancel();
                    $failures[$index] = $failure;
                    $failed++;
                }

                if ($answered === self::CONCURRENT && $failed === $answered) {
                    break;
                }
            }
        } finally {
            foreach ($responses as $index => $response) {
                if (!isset($done[$index])) {
                    $response->cancel();
                    $failures[$index] = 'Not waited for: the image proxy does not answer';
                }
            }
        }

        return ['covers' => array_values($covers), 'failures' => $failures];
    }

    /**
     * Null for a picture; else what came instead: an error page, or the dev proxy's "?" placeholder for a missing
     * source (production answers 404)
     */
    private static function whyNoCover(ResponseInterface $response): null|string
    {
        $headers = $response->getHeaders(false);
        $type = $headers['content-type'][0] ?? '';

        return match (true) {
            $response->getStatusCode() !== 200 => sprintf('The image proxy answered %d', $response->getStatusCode()),
            str_starts_with(strtolower($type), 'image/') === false => 'The image proxy did not answer with a picture',
            strtoupper($headers['x-cache-status'][0] ?? '') === 'PLACEHOLDER' => 'The picture is not in storage (placeholder)',
            default => null,
        };
    }
}
