<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Exceptions\OnlineTimelapseRenderFailed;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseComposer;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;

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
        self::assertSame((string) OnlineTimelapseComposer::FFMPEG_MAX_ALLOC_BYTES, $arguments[array_search('-max_alloc', $arguments, true) + 1], 'no allocation above the cap');
    }

    /**
     * A hostile chunk (venue.md §5 "Limits of a hostile chunk"): 300 entries pointing at one 8 MB picture would write
     * 2.4 GB - a slice that overlaps the one before, lies past the file or declares a huge size is never read
     */
    public function testOverlappingOutOfRangeAndHugeSlicesAreLeftOut(): void
    {
        $a = self::jpeg(64, 36);
        $b = self::jpeg(64, 36);
        $path = $this->directory . '/hostile.mjpeg';
        file_put_contents($path, $a . $b);
        $size = strlen($a . $b);
        $chunk = ['path' => $path, 'manifest' => [
            ['offset' => 0, 'length' => strlen($a), 'captureMs' => self::RUN + 1_000],
            ['offset' => 0, 'length' => strlen($a), 'captureMs' => self::RUN + 2_000],
            ['offset' => 2, 'length' => strlen($a) - 2, 'captureMs' => self::RUN + 2_500],
            ['offset' => strlen($a), 'length' => strlen($b), 'captureMs' => self::RUN + 3_000],
            ['offset' => strlen($a), 'length' => strlen($b), 'captureMs' => self::RUN + 4_000],
            ['offset' => $size, 'length' => 4, 'captureMs' => self::RUN + 5_000],
            ['offset' => $size - 2, 'length' => PHP_INT_MAX, 'captureMs' => self::RUN + 6_000],
            ['offset' => PHP_INT_MAX - 3, 'length' => 100, 'captureMs' => self::RUN + 7_000],
        ]];
        $logger = new InMemoryLogger();

        $composition = new OnlineTimelapseComposer($logger)->compose($this->directory, [$chunk], self::RUN, null, [], '', 1);

        self::assertSame(2, $composition->frames, 'each byte of the chunk read once at most');
        self::assertSame($a . $b, file_get_contents($this->directory . '/' . OnlineTimelapseComposer::FRAMES_FILE));
        self::assertTrue($logger->hasRecord('info', 'left out of a time-lapse'));
        self::assertSame(['slice' => 6, 'picture' => 0, 'dimensions' => 0, 'size' => 0], $logger->records[0]['context']['left_out'] ?? null);
    }

    /**
     * Full HD a side and 2.1 Mpx at most, one size for the whole run (either way round - a phone turned mid-run keeps
     * its pictures): a picture that breaks it is left out, the video is made of the rest
     */
    public function testPicturesTooLargeOrOfAnotherSizeAreLeftOut(): void
    {
        $chunks = [$this->chunk('a', [
            [self::jpeg(1_921, 8), self::RUN + 1_000],
            [self::jpeg(1_800, 1_200), self::RUN + 2_000],
            [self::jpeg(64, 36), self::RUN + 3_000],
            [self::jpeg(36, 64), self::RUN + 4_000],
            [self::jpeg(100, 50), self::RUN + 5_000],
            [self::jpeg(64, 36), self::RUN + 6_000],
        ])];
        $logger = new InMemoryLogger();

        $composition = new OnlineTimelapseComposer($logger)->compose($this->directory, $chunks, self::RUN, null, [], '', 1);

        self::assertSame(3, $composition->frames);
        self::assertSame(['slice' => 0, 'picture' => 0, 'dimensions' => 2, 'size' => 1], $logger->records[0]['context']['left_out'] ?? null);
        self::assertSame('36x64', $logger->records[0]['context']['run_size'] ?? null);
    }

    /**
     * The run's size is the one most pictures have - an odd first picture (another device, a smaller stream) is the one
     * left out, never the rest of the video
     */
    public function testAnOddFirstPictureDoesNotDecideTheRunsSize(): void
    {
        $chunks = [$this->chunk('a', [
            [self::jpeg(100, 50), self::RUN + 1_000],
            [self::jpeg(64, 36), self::RUN + 2_000],
            [self::jpeg(64, 36), self::RUN + 3_000],
            [self::jpeg(36, 64), self::RUN + 4_000],
        ])];
        $logger = new InMemoryLogger();

        $composition = new OnlineTimelapseComposer($logger)->compose($this->directory, $chunks, self::RUN, null, [], '', 1);

        self::assertSame(3, $composition->frames);
        self::assertSame(['slice' => 0, 'picture' => 0, 'dimensions' => 0, 'size' => 1], $logger->records[0]['context']['left_out'] ?? null);
        self::assertStringNotContainsString(',Clock,,0,0,0,,0:01', (string) file_get_contents($this->directory . '/' . OnlineTimelapseComposer::SUBTITLES_FILE));
    }

    /**
     * More pictures than frames.mjpeg may hold is the video's failure of its own (`too_large`, never taken again -
     * OnlineTimelapseVideo::FINAL_FAILURES), not a disk filled by one run
     */
    public function testTheFramesFileHasACap(): void
    {
        $picture = self::jpeg(64, 36);
        $chunks = [$this->chunk('a', [
            [$picture, self::RUN + 1_000],
            [$picture, self::RUN + 2_000],
            [$picture, self::RUN + 3_000],
        ])];

        $two = new OnlineTimelapseComposer(maxFramesBytes: 2 * strlen($picture))->compose($this->directory, [$this->chunk('b', [[$picture, self::RUN + 1_000], [$picture, self::RUN + 2_000]])], self::RUN, null, [], '', 1);
        self::assertSame(2, $two->frames, 'up to the cap');

        $this->expectException(OnlineTimelapseRenderFailed::class);
        $this->expectExceptionMessage('too_large');

        new OnlineTimelapseComposer(maxFramesBytes: 3 * strlen($picture) - 1)->compose($this->directory, $chunks, self::RUN, null, [], '', 1);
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
