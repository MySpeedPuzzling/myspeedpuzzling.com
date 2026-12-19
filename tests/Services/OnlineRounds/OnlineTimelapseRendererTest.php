<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Entity\OnlineTimelapseVideo;
use SpeedPuzzling\Web\Services\OnlineRounds\FakeOnlineMediaStorage;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseComposer;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseRenderer;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\FakeOnlineTimelapseFfmpeg;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Value\OnlineTimelapseRenderJob;
use Symfony\Component\Clock\MockClock;

/**
 * The time-lapse worker's one attempt (venue.md §5): the event's logo is an organiser's upload, so above
 * EVENT_LOGO_MAX_BYTES or EVENT_LOGO_MAX_SIDE it is left out before it is copied or decoded - the video has our logo
 * alone and an info log says why. The rest of the pipeline: OnlineTimelapseRenderTest.
 */
final class OnlineTimelapseRendererTest extends TestCase
{
    private const int RUN = 1_800_000_000_000;

    public function testAnEventLogoAboveTwoMegabytesOrFourThousandPixelsIsLeftOut(): void
    {
        $small = self::png(40, 20);
        $wide = self::png(OnlineTimelapseRenderer::EVENT_LOGO_MAX_SIDE + 1, 2);
        $heavy = $small . str_repeat("\0", OnlineTimelapseRenderer::EVENT_LOGO_MAX_BYTES);

        self::assertSame([true, false], $this->logosOf('logos/small.png', $small));
        self::assertSame([false, true], $this->logosOf('logos/wide.png', $wide));
        self::assertSame([false, true], $this->logosOf('logos/heavy.png', $heavy));
    }

    /**
     * Every attempt has its own work directory, so one of a killed worker is never visited again: the next render sweeps
     * every `msp-timelapse-*` untouched for longer than a claim stays valid, and leaves a younger one (maybe in use)
     */
    public function testAWorkDirectoryOfAnAttemptThatDiedIsSweptByAge(): void
    {
        $base = rtrim(sys_get_temp_dir(), '/') . '/msp-timelapse-' . bin2hex(random_bytes(6));
        mkdir($base . '-dead');
        mkdir($base . '-alive');
        file_put_contents($base . '-dead/frames.mjpeg', 'frames');
        file_put_contents($base . '-alive/frames.mjpeg', 'frames');
        $written = filemtime($base . '-dead/frames.mjpeg');
        self::assertNotFalse($written);
        touch($base . '-dead', $written - OnlineTimelapseVideo::STALE_AFTER_SECONDS - 60);
        touch($base . '-alive', $written - OnlineTimelapseVideo::STALE_AFTER_SECONDS + 600);

        // The next render, whatever video it makes
        $this->logosOf('logos/small.png', self::png(40, 20));

        self::assertDirectoryDoesNotExist($base . '-dead');
        self::assertDirectoryExists($base . '-alive');
        OnlineTimelapseRenderer::remove($base . '-alive');
    }

    /**
     * @return array{0: bool, 1: bool} whether ffmpeg got the event's logo, whether an info log said it is too large
     */
    private function logosOf(string $path, string $logo): array
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $filesystem->write($path, $logo);
        $storage = new FakeOnlineMediaStorage(new MockClock(TestClock::now()));
        $storage->putContent(OnlineMediaStore::Dedicated, 'chunk.mjpeg', self::jpeg());
        $ffmpeg = new FakeOnlineTimelapseFfmpeg();
        $logger = new InMemoryLogger();

        $renderer = new OnlineTimelapseRenderer($storage, new OnlineTimelapseComposer(), $ffmpeg, $filesystem, $logger, dirname(__DIR__, 3), 1);
        $renderer->render(new OnlineTimelapseRenderJob(
            videoId: '0194f5a0-0000-7000-8000-000000000001',
            claimToken: 'a1b2c3d4e5f60718',
            objectKey: 'online/video.mp4',
            runStartedAtMs: self::RUN,
            finishedAtMs: null,
            caption: 'Cup · Round',
            eventLogo: $path,
            chunks: [['store' => OnlineMediaStore::Dedicated, 'key' => 'chunk.mjpeg', 'manifest' => [['offset' => 0, 'length' => strlen(self::jpeg()), 'captureMs' => self::RUN + 1_000]]]],
        ));

        self::assertCount(1, $ffmpeg->runs);
        $eventLogo = array_filter($ffmpeg->runs[0]['arguments'], static fn (string $argument): bool => str_ends_with($argument, '/event-logo.png'));

        return [$eventLogo !== [], $logger->hasRecord('info', 'event logo is too large')];
    }

    private static function jpeg(): string
    {
        static $jpeg = null;

        if ($jpeg === null) {
            $image = imagecreatetruecolor(64, 36);
            self::assertNotFalse($image);
            ob_start();
            imagejpeg($image, null, 70);
            $jpeg = (string) ob_get_clean();
        }

        return $jpeg;
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private static function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
