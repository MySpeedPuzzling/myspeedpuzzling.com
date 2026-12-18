<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Exceptions\OnlineTimelapseRenderFailed;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseComposer;
use SpeedPuzzling\Web\Services\OnlineRounds\ProcessOnlineTimelapseFfmpeg;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The real encode where ffmpeg exists (the app image since part G PR 2 - the Dockerfile's check: libx264 + the `ass`
 * filter; skipped where it does not, the rest of the pipeline runs on FakeOnlineTimelapseFfmpeg): what the composer
 * hands ffmpeg makes a playable H.264 MP4 of the right size and length - the clock and caption burnt in by libass, two
 * logos - and a broken input is a recorded failure, not an exception of ffmpeg's.
 */
final class OnlineTimelapseFfmpegSmokeTest extends TestCase
{
    private const int RUN = 1_800_000_000_000;

    private string $directory;

    protected function setUp(): void
    {
        if (!new ProcessOnlineTimelapseFfmpeg('ffmpeg')->isAvailable()) {
            self::markTestSkipped('No ffmpeg here (the app image has it).');
        }

        $this->directory = sys_get_temp_dir() . '/msp-timelapse-smoke-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        if (!isset($this->directory)) {
            return;
        }

        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    public function testTheComposedArgumentsMakeAPlayableVideo(): void
    {
        $bytes = '';
        $manifest = [];

        for ($frame = 0; $frame < 45; $frame++) {
            $image = imagecreatetruecolor(320, 180);
            self::assertNotFalse($image);
            imagefilledrectangle($image, $frame * 7, 40, $frame * 7 + 30, 140, (int) imagecolorallocate($image, 230, 120, 60));
            ob_start();
            imagejpeg($image, null, 80);
            $jpeg = (string) ob_get_clean();
            $manifest[] = ['offset' => strlen($bytes), 'length' => strlen($jpeg), 'captureMs' => self::RUN + 1_500 + $frame * 3_000];
            $bytes .= $jpeg;
        }

        file_put_contents($this->directory . '/chunk.mjpeg', $bytes);
        $logo = imagecreatetruecolor(64, 64);
        self::assertNotFalse($logo);
        imagepng($logo, $this->directory . '/logo.png');

        $composition = new OnlineTimelapseComposer()->compose(
            $this->directory,
            [['path' => $this->directory . '/chunk.mjpeg', 'manifest' => $manifest]],
            self::RUN,
            136_000,
            [$this->directory . '/logo.png', $this->directory . '/logo.png'],
            'Online Test Cup · Online Round',
            1,
        );
        new ProcessOnlineTimelapseFfmpeg('ffmpeg')->run($composition->arguments, $this->directory, 120);

        self::assertFileExists($composition->outputPath);
        $video = (string) file_get_contents($composition->outputPath);
        self::assertSame('ftyp', substr($video, 4, 4), 'an MP4');
        self::assertLessThan(strpos($video, 'mdat'), strpos($video, 'moov'), '+faststart: plays before it is all loaded');

        $ffprobe = new ExecutableFinder()->find('ffprobe');

        if ($ffprobe !== null) {
            $probe = new Process([$ffprobe, '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=codec_name,width,height,pix_fmt:format=duration', '-of', 'json', $composition->outputPath]);
            $probe->mustRun();
            /** @var array{streams: list<array{codec_name: string, width: int, height: int, pix_fmt: string}>, format: array{duration: string}} $info */
            $info = json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['codec_name' => 'h264', 'width' => 1280, 'height' => 720, 'pix_fmt' => 'yuv420p'], $info['streams'][0]);
            self::assertEqualsWithDelta($composition->durationMs / 1000, (float) $info['format']['duration'], 0.3);
        }
    }

    public function testFfmpegRefusingIsARecordedFailure(): void
    {
        file_put_contents($this->directory . '/' . OnlineTimelapseComposer::FRAMES_FILE, 'not pictures');

        $this->expectException(OnlineTimelapseRenderFailed::class);
        $this->expectExceptionMessage('ffmpeg');

        new ProcessOnlineTimelapseFfmpeg('ffmpeg')->run(['-hide_banner', '-nostdin', '-loglevel', 'error', '-y', '-f', 'mjpeg', '-i', OnlineTimelapseComposer::FRAMES_FILE, OnlineTimelapseComposer::OUTPUT_FILE], $this->directory, 60);
    }
}
