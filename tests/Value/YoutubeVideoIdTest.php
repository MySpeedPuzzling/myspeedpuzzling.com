<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\YoutubeVideoId;

/**
 * The organiser's YouTube link (venue-parts.md §3 "As built: B"): every shape YouTube hands out for a live stream gives
 * the 11-character id; anything else - another site, a channel, a stream key, a script - gives nothing.
 */
final class YoutubeVideoIdTest extends TestCase
{
    private const string ID = 'dQw4w9WgXcQ';

    /**
     * @return iterable<string, array{string}>
     */
    public static function youtubeLinks(): iterable
    {
        yield 'watch' => ['https://www.youtube.com/watch?v=' . self::ID];
        yield 'watch with more' => ['https://www.youtube.com/watch?feature=share&v=' . self::ID . '&t=42s'];
        yield 'no scheme' => ['youtube.com/watch?v=' . self::ID];
        yield 'phone' => ['https://m.youtube.com/watch?v=' . self::ID];
        yield 'short link' => ['https://youtu.be/' . self::ID . '?si=abc'];
        yield 'live' => ['https://www.youtube.com/live/' . self::ID . '?si=abc'];
        yield 'embed' => ['https://www.youtube.com/embed/' . self::ID];
        yield 'nocookie embed' => ['https://www.youtube-nocookie.com/embed/' . self::ID];
        yield 'shorts' => ['https://youtube.com/shorts/' . self::ID];
        yield 'spaces around' => ['  https://youtu.be/' . self::ID . "\n"];
        yield 'http' => ['http://www.youtube.com/watch?v=' . self::ID];
    }

    #[DataProvider('youtubeLinks')]
    public function testTheIdOfEveryShapeOfALink(string $link): void
    {
        $video = YoutubeVideoId::fromLink($link);

        self::assertNotNull($video);
        self::assertSame(self::ID, $video->id);
        self::assertSame('https://www.youtube.com/watch?v=' . self::ID, $video->watchUrl());
        self::assertSame('https://i.ytimg.com/vi/' . self::ID . '/hqdefault.jpg', $video->thumbnailUrl());
        self::assertStringStartsWith('https://www.youtube-nocookie.com/embed/' . self::ID . '?', $video->embedUrl());
    }

    /**
     * @return iterable<string, array{null|string}>
     */
    public static function notVideos(): iterable
    {
        yield 'nothing' => [null];
        yield 'empty' => [''];
        yield 'another site' => ['https://example.com/watch?v=' . self::ID];
        yield 'a look-alike host' => ['https://youtube.com.example.com/watch?v=' . self::ID];
        yield 'a channel' => ['https://www.youtube.com/@channel/live'];
        yield 'a stream key' => ['abcd-efgh-ijkl-mnop-qrst'];
        yield 'a script' => ['javascript:alert(1)'];
        yield 'a rtmp address' => ['rtmp://a.rtmp.youtube.com/live2/' . self::ID];
        yield 'a short id' => ['https://youtu.be/abc'];
        yield 'a long id' => ['https://youtu.be/' . self::ID . 'X'];
        yield 'a quote in the id' => ['https://www.youtube.com/watch?v=dQw4w9WgX"Q'];
        yield 'credentials' => ['https://user:pass@www.youtube.com/watch?v=' . self::ID];
        yield 'a port' => ['https://www.youtube.com:8443/watch?v=' . self::ID];
        yield 'an array of ids' => ['https://www.youtube.com/watch?v[]=' . self::ID];
        yield 'too long' => ['https://www.youtube.com/watch?v=' . self::ID . '&x=' . str_repeat('a', 300)];
    }

    #[DataProvider('notVideos')]
    public function testNothingElseIsAVideo(null|string $link): void
    {
        self::assertNull(YoutubeVideoId::fromLink($link));
    }
}
