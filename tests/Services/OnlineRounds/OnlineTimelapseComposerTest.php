<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Exceptions\OnlineTimelapseRenderFailed;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseComposer;

/**
 * What the time-lapse worker hands ffmpeg (venue.md §5 "As built: G, pull request 2"): the run's pictures in order,
 * anything broken, earlier or out of order left out, landscape or portrait by most pictures, the round clock on every
 * picture, the final time and the caption held at the end (an organiser's text as plain text), at most two logos that
 * exist, and ffmpeg reading only files of its work directory. The real encode: OnlineTimelapseFfmpegSmokeTest.
 */
final class OnlineTimelapseComposerTest extends TestCase
{
    private const int RUN = 1_800_000_000_000;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/msp-timelapse-composer-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    public function testThePicturesInOrderWithTheClockTheFinalTimeAndTheCaption(): void
    {
        $landscape = self::jpeg(64, 36);
        $chunks = [
            $this->chunk('a', [
                [$landscape, self::RUN + 1_000],
                ['not a jpeg at all', self::RUN + 4_000],
                [substr($landscape, 0, -2), self::RUN + 5_000],
                [$landscape, self::RUN + 7_000],
            ]),
            $this->chunk('b', [
                [$landscape, self::RUN + 6_000],
                [$landscape, self::RUN - 1_000],
                [$landscape, self::RUN + 3_725_000],
            ]),
        ];
        $logo = $this->directory . '/logo.png';
        file_put_contents($logo, 'png');

        $composition = new OnlineTimelapseComposer()->compose($this->directory, $chunks, self::RUN, 3_726_400, [$logo, $this->directory . '/missing.png', $logo, $logo], 'Cup {\\b1}Final\\N · Round 1', 2);

        self::assertSame(3, $composition->frames, 'broken, earlier and out-of-order pictures are left out');
        self::assertSame([1280, 720], [$composition->width, $composition->height]);
        self::assertSame(100 + OnlineTimelapseComposer::HOLD_SECONDS * 1000, $composition->durationMs);
        self::assertSame(str_repeat($landscape, 3), file_get_contents($this->directory . '/' . OnlineTimelapseComposer::FRAMES_FILE));

        $subtitles = (string) file_get_contents($this->directory . '/' . OnlineTimelapseComposer::SUBTITLES_FILE);
        self::assertStringContainsString(',Clock,,0,0,0,,0:01', $subtitles);
        self::assertStringContainsString(',Clock,,0,0,0,,0:07', $subtitles);
        self::assertStringContainsString(',Clock,,0,0,0,,1:02:05', $subtitles);
        self::assertStringContainsString(',Final,,0,0,0,,1:02:06', $subtitles);
        self::assertMatchesRegularExpression('/,Caption,,0,0,0,,Cup .*Final.* · Round 1\n/', $subtitles);
        self::assertStringNotContainsString('{', $subtitles, 'no override block of an organiser\'s text');
        self::assertStringNotContainsString('\\N', $subtitles);

        $arguments = $composition->arguments;
        self::assertCount(2, array_keys($arguments, $logo, true), 'two logos at most, only files that exist');
        self::assertCount(3, array_keys($arguments, '-protocol_whitelist', true));
        self::assertSame('file', $arguments[array_search('-protocol_whitelist', $arguments, true) + 1]);
        self::assertContains('libx264', $arguments);
        self::assertContains('+faststart', $arguments);
        self::assertSame('2', $arguments[array_search('-threads', $arguments, true) + 1]);
        self::assertSame(OnlineTimelapseComposer::OUTPUT_FILE, $arguments[array_key_last($arguments)]);
    }

    public function testMostlyPortraitPicturesMakeAPortraitVideoAndNoFinalTimeKeepsTheLastClock(): void
    {
        $chunks = [$this->chunk('a', [
            [self::jpeg(36, 64), self::RUN + 3_000],
            [self::jpeg(36, 64), self::RUN + 6_000],
            [self::jpeg(64, 36), self::RUN + 9_000],
        ])];

        $composition = new OnlineTimelapseComposer()->compose($this->directory, $chunks, self::RUN, null, [], '', 1);

        self::assertSame([720, 1280], [$composition->width, $composition->height]);
        $subtitles = (string) file_get_contents($this->directory . '/' . OnlineTimelapseComposer::SUBTITLES_FILE);
        self::assertStringNotContainsString(',Final,', $subtitles);
        self::assertStringNotContainsString(',Caption,,0,0,0,,', $subtitles);
        self::assertSame(2, substr_count($subtitles, ',Clock,,0,0,0,,0:09'), 'the last picture, then held');
    }

    public function testNoUsablePictureIsAFailureOfItsOwn(): void
    {
        $this->expectException(OnlineTimelapseRenderFailed::class);
        $this->expectExceptionMessage('no_pictures');

        new OnlineTimelapseComposer()->compose($this->directory, [$this->chunk('a', [['broken', self::RUN + 1_000]])], self::RUN, null, [], '', 1);
    }

    public function testTheClockLooksLikeTheRoundsClock(): void
    {
        self::assertSame('0:00', OnlineTimelapseComposer::clockText(-5));
        self::assertSame('0:59', OnlineTimelapseComposer::clockText(59_999));
        self::assertSame('59:59', OnlineTimelapseComposer::clockText(3_599_000));
        self::assertSame('1:00:00', OnlineTimelapseComposer::clockText(3_600_000));
        self::assertSame('2:03:04', OnlineTimelapseComposer::clockText(7_384_500));
    }

    /**
     * @param list<array{0: string, 1: int}> $frames picture bytes and capture moment
     * @return array{path: string, manifest: list<array{offset: int, length: int, captureMs: int}>}
     */
    private function chunk(string $name, array $frames): array
    {
        $bytes = '';
        $manifest = [];

        foreach ($frames as [$frame, $captureMs]) {
            $manifest[] = ['offset' => strlen($bytes), 'length' => strlen($frame), 'captureMs' => $captureMs];
            $bytes .= $frame;
        }

        $path = $this->directory . '/' . $name . '.mjpeg';
        file_put_contents($path, $bytes);

        return ['path' => $path, 'manifest' => $manifest];
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private static function jpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        ob_start();
        imagejpeg($image, null, 70);

        return (string) ob_get_clean();
    }
}
