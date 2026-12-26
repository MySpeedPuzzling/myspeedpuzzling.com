<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Broadcast;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use SpeedPuzzling\Web\Services\Broadcast\YoutubeOembed;
use SpeedPuzzling\Web\Value\YoutubeEmbedCheck;
use SpeedPuzzling\Web\Value\YoutubeVideoId;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The Broadcast's stream checked with YouTube's oEmbed (venue-parts.md §3 "As built: B"): what each answer means (the
 * statuses YouTube really gave on 2026-12-25, YoutubeEmbedCheck), that YouTube's trouble never becomes a refusal, and
 * that nothing but the video's plain watch link leaves us.
 */
final class YoutubeOembedTest extends TestCase
{
    private const string VIDEO = 'Ab3_dEf-9hZ';

    /**
     * @return iterable<string, array{int, YoutubeEmbedCheck, null|bool}>
     */
    public static function answers(): iterable
    {
        yield 'plays in other sites (a scheduled stream too)' => [200, YoutubeEmbedCheck::Embeddable, true];
        yield '"Allow embedding" turned off' => [401, YoutubeEmbedCheck::EmbeddingOff, false];
        yield 'a private video' => [403, YoutubeEmbedCheck::Private, null];
        yield 'an unknown id, one way' => [400, YoutubeEmbedCheck::NotFound, null];
        yield 'an unknown id, the other way' => [404, YoutubeEmbedCheck::NotFound, null];
        yield 'YouTube in trouble' => [500, YoutubeEmbedCheck::Unchecked, null];
        yield 'YouTube unavailable' => [503, YoutubeEmbedCheck::Unchecked, null];
        yield 'too many requests' => [429, YoutubeEmbedCheck::Unchecked, null];
    }

    #[DataProvider('answers')]
    public function testEachAnswerMeansOneThing(int $status, YoutubeEmbedCheck $expected, null|bool $embeddable): void
    {
        $log = new TestHandler();
        $check = new YoutubeOembed(new MockHttpClient(new MockResponse('whatever', ['http_code' => $status])), new Logger('test', [$log]));

        $result = $check->check($this->video());

        self::assertSame($expected, $result);
        self::assertSame($embeddable, $result->embeddable());
        // Only an answer we cannot read is logged, and never above info: YouTube's trouble is nobody's to look at
        self::assertSame($expected === YoutubeEmbedCheck::Unchecked ? [Level::Info] : [], array_map(static fn ($record): Level => $record->level, $log->getRecords()));
    }

    public function testNoAnswerIsUncheckedAndLoggedAtInfo(): void
    {
        $log = new TestHandler();
        $check = new YoutubeOembed(new MockHttpClient(new MockResponse('', ['error' => 'Idle timeout reached'])), new Logger('test', [$log]));

        self::assertSame(YoutubeEmbedCheck::Unchecked, $check->check($this->video()));
        $records = $log->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Info, $records[0]->level);
        self::assertArrayHasKey('exception', $records[0]->context);
    }

    public function testOnlyThePlainWatchLinkGoesToYoutubeWithinThreeSeconds(): void
    {
        $seen = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse('{}', ['http_code' => 200]);
        });

        // Whatever the organiser pasted (a share token, a time), only the id travels
        $video = YoutubeVideoId::fromLink('https://youtu.be/' . self::VIDEO . '?si=SHARED-BY-SOMEBODY&t=42');
        self::assertNotNull($video);
        (new YoutubeOembed($client, new Logger('test', [new TestHandler()])))->check($video);

        self::assertCount(1, $seen);
        self::assertSame('GET', $seen[0]['method']);
        self::assertSame('https://www.youtube.com/oembed?url=https://www.youtube.com/watch%3Fv%3D' . self::VIDEO . '&format=json', $seen[0]['url']);
        self::assertSame('', $seen[0]['options']['body'] ?? '');
        $headers = $seen[0]['options']['headers'] ?? [];
        self::assertIsArray($headers);
        foreach ($headers as $header) {
            self::assertIsString($header);
            self::assertDoesNotMatchRegularExpression('/^(cookie|authorization|referer|x-)/i', $header);
        }
        self::assertSame(3.0, $seen[0]['options']['timeout'] ?? null);
        self::assertSame(3.0, $seen[0]['options']['max_duration'] ?? null);
    }

    private function video(): YoutubeVideoId
    {
        $video = YoutubeVideoId::fromLink('https://www.youtube.com/watch?v=' . self::VIDEO);
        self::assertNotNull($video);

        return $video;
    }
}
