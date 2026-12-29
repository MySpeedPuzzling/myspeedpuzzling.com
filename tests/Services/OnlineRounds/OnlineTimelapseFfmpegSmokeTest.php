<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Exceptions\OnlineTimelapseRenderFailed;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseComposer;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseRenderer;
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
            imagefilledrectangle($image, $frame * 7, 60, $frame * 7 + 30, 140, (int) imagecolorallocate($image, 230, 120, 60));
            // Stays in place: its colour is looked up in the video
            imagefilledrectangle($image, 140, 20, 180, 50, (int) imagecolorallocate($image, 230, 120, 60));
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
            self::assertColourKept($composition->outputPath, $this->directory . '/frame.png');
            self::assertEqualsWithDelta($composition->durationMs / 1000, (float) $info['format']['duration'], 0.3);
        }
    }

    /**
     * The largest event logo the worker lets through (OnlineTimelapseRenderer::EVENT_LOGO_MAX_SIDE a side, here 16 bits
     * per channel with alpha - the costliest PNG to decode: 128 MB) decodes and encodes under ffmpeg's `-max_alloc`
     * (OnlineTimelapseComposer::FFMPEG_MAX_ALLOC_BYTES): an allowed logo is never lost or fails an event's videos
     */
    public function testTheLargestAllowedLogoEncodesUnderTheAllocationCap(): void
    {
        $side = OnlineTimelapseRenderer::EVENT_LOGO_MAX_SIDE;
        $logo = $this->directory . '/event-logo.png';
        new Process(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-f', 'lavfi', '-i', sprintf('color=c=0x3366cc:s=%dx%d', $side, $side), '-frames:v', '1', '-pix_fmt', 'rgba64be', $logo])->mustRun();
        self::assertLessThanOrEqual(OnlineTimelapseRenderer::EVENT_LOGO_MAX_BYTES, filesize($logo));
        // Decoded under the cap the composer passes, any error fatal (in the video ffmpeg would only leave the logo out)
        new Process(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-xerror', '-max_alloc', (string) OnlineTimelapseComposer::FFMPEG_MAX_ALLOC_BYTES, '-i', $logo, '-vf', 'scale=-1:79', '-frames:v', '1', '-f', 'null', '-'])->mustRun();

        $image = imagecreatetruecolor(1280, 720);
        self::assertNotFalse($image);
        ob_start();
        imagejpeg($image, null, 80);
        $jpeg = (string) ob_get_clean();
        file_put_contents($this->directory . '/chunk.mjpeg', $jpeg . $jpeg);

        $composition = new OnlineTimelapseComposer()->compose(
            $this->directory,
            [['path' => $this->directory . '/chunk.mjpeg', 'manifest' => [
                ['offset' => 0, 'length' => strlen($jpeg), 'captureMs' => self::RUN + 1_000],
                ['offset' => strlen($jpeg), 'length' => strlen($jpeg), 'captureMs' => self::RUN + 4_000],
            ]]],
            self::RUN,
            5_000,
            [dirname(__DIR__, 3) . OnlineTimelapseRenderer::OUR_LOGO, $logo],
            'Cup · Round',
            1,
        );
        new ProcessOnlineTimelapseFfmpeg('ffmpeg')->run($composition->arguments, $this->directory, 120);

        self::assertGreaterThan(0, filesize($composition->outputPath));
    }

    public function testFfmpegRefusingIsARecordedFailure(): void
    {
        file_put_contents($this->directory . '/' . OnlineTimelapseComposer::FRAMES_FILE, 'not pictures');

        $this->expectException(OnlineTimelapseRenderFailed::class);
        $this->expectExceptionMessage('ffmpeg');

        new ProcessOnlineTimelapseFfmpeg('ffmpeg')->run(['-hide_banner', '-nostdin', '-loglevel', 'error', '-y', '-f', 'mjpeg', '-i', OnlineTimelapseComposer::FRAMES_FILE, OnlineTimelapseComposer::OUTPUT_FILE], $this->directory, 60);
    }

    /**
     * The colours come out as they were taken - a wrong colour range washes them out or makes them too strong
     */
    private static function assertColourKept(string $video, string $frame): void
    {
        new Process(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-ss', '1', '-i', $video, '-frames:v', '1', $frame])->mustRun();
        $image = imagecreatefrompng($frame);
        self::assertNotFalse($image);
        // The middle of the rectangle that stays: 160×35 in a 320×180 frame, four times as large in the video
        $colour = imagecolorsforindex($image, (int) imagecolorat($image, 640, 140));

        self::assertEqualsWithDelta(230, $colour['red'], 6);
        self::assertEqualsWithDelta(120, $colour['green'], 6);
        self::assertEqualsWithDelta(60, $colour['blue'], 6);
    }
}
