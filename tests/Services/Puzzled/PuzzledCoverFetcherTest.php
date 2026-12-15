<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Puzzled;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCoverFetcher;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The covers of the server-drawn Puzzled pictures: asked for all at once, given back in the order asked, and whatever
 * goes wrong with one of them is a null in its place - never an exception.
 */
final class PuzzledCoverFetcherTest extends TestCase
{
    public function testEveryCoverIsAskedForBeforeTheFirstAnswerIsRead(): void
    {
        $asked = 0;
        /** @var list<int> $askedWhenRead */
        $askedWhenRead = [];
        $fetcher = $this->fetcher(static function (string $method, string $url) use (&$asked, &$askedWhenRead): MockResponse {
            $asked++;

            return new MockResponse((static function () use ($url, &$asked, &$askedWhenRead): \Generator {
                $askedWhenRead[] = $asked;
                yield self::picture($url);
            })(), ['response_headers' => ['Content-Type' => 'image/jpeg']]);
        });

        $paths = array_map(static fn (int $number): string => "cover-{$number}.jpg", range(1, 9));
        $fetched = $fetcher->fetch($paths, 'puzzle_large', 6.0);

        // One after another would read the first answer with a single cover asked for
        self::assertSame(array_fill(0, 9, 9), $askedWhenRead);
        self::assertSame(array_map(static fn (string $path): string => self::picture('http://images.test/preset:puzzle_large/plain/' . $path), $paths), $fetched['covers']);
        self::assertSame([], $fetched['failures']);
    }

    public function testACoverThatCannotBeHadIsNullInItsPlace(): void
    {
        $picture = ['response_headers' => ['Content-Type' => 'image/jpeg']];
        $fetcher = $this->fetcher(static fn (string $method, string $url): MockResponse => match (basename($url)) {
            'silent.jpg' => new MockResponse(['half a picture', ''], $picture), // '' = the idle timeout
            'broken.jpg' => new MockResponse((static function (): \Generator {
                yield 'half a picture';
                yield new TransportException('transfer closed');
            })(), $picture),
            'refused.jpg' => new MockResponse('', ['error' => 'Connection refused']),
            'error.jpg' => new MockResponse(str_repeat('x', 500), ['http_code' => 502] + $picture),
            'page.jpg' => new MockResponse(str_repeat('x', 500), ['response_headers' => ['Content-Type' => 'text/html']]),
            'placeholder.jpg' => new MockResponse(str_repeat('x', 500), ['response_headers' => ['Content-Type' => 'image/jpeg', 'X-Cache-Status' => 'PLACEHOLDER']]),
            'tiny.jpg' => new MockResponse('x', $picture),
            default => new MockResponse(self::picture($url), $picture),
        });

        $paths = ['first.jpg', 'silent.jpg', 'broken.jpg', null, 'refused.jpg', 'error.jpg', 'page.jpg', 'placeholder.jpg', 'tiny.jpg', 'last.jpg'];
        $fetched = $fetcher->fetch($paths, 'puzzle_large', 6.0);

        $url = 'http://images.test/preset:puzzle_large/plain/';
        self::assertSame([self::picture($url . 'first.jpg'), null, null, null, null, null, null, null, null, self::picture($url . 'last.jpg')], $fetched['covers']);

        // A place without a picture was never asked for, so it is no failure
        $failures = $fetched['failures'];
        ksort($failures);
        self::assertSame([1, 2, 4, 5, 6, 7, 8], array_keys($failures));
        self::assertInstanceOf(TransportException::class, $failures[2]);
    }

    public function testTheLimitIsGivenToEveryRequest(): void
    {
        $limits = [];
        $fetcher = $this->fetcher(static function (string $method, string $url, array $options) use (&$limits): MockResponse {
            $limits[] = $options['max_duration'] ?? null;

            return new MockResponse(self::picture($url), ['response_headers' => ['Content-Type' => 'image/jpeg']]);
        });

        $fetcher->fetch(['a.jpg', 'b.jpg'], 'puzzle_large', 6.0);

        self::assertSame([6.0, 6.0], $limits);
    }

    private static function picture(string $url): string
    {
        return str_pad($url, 200, '.');
    }

    /**
     * @param callable(string, string, array<mixed>): MockResponse $imageProxy
     */
    private function fetcher(callable $imageProxy): PuzzledCoverFetcher
    {
        return new PuzzledCoverFetcher(new MockHttpClient($imageProxy), 'http://images.test/');
    }
}
