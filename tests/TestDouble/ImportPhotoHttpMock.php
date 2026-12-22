<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Test replacement for the client that fetches a player's Puzzle Tracker photos (ImportPhotoFile): every photo is a small
 * picture, unless the test says otherwise for the part of the address it names. Static, like the other HTTP mocks.
 */
final class ImportPhotoHttpMock
{
    /** @var list<string> */
    private static array $urls = [];

    /** @var array<string, int|string> part of the address => the status, or the body of a 200 */
    private static array $answers = [];

    public static function client(): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url): ResponseInterface {
            self::$urls[] = $url;

            foreach (self::$answers as $part => $answer) {
                if (str_contains($url, $part)) {
                    if ($answer === 0) {
                        throw new TransportException('Could not reach ' . $url);
                    }

                    return is_int($answer) ? new MockResponse('', ['http_code' => $answer]) : new MockResponse($answer, ['http_code' => 200]);
                }
            }

            return new MockResponse(PuzzledCoversHttpMock::png(), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'image/png']]);
        });
    }

    /**
     * @param int|string $answer a status (0 = no connection), or the body of a 200
     */
    public static function answer(string $partOfAddress, int|string $answer): void
    {
        self::$answers[$partOfAddress] = $answer;
    }

    public static function reset(): void
    {
        self::$urls = [];
        self::$answers = [];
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
