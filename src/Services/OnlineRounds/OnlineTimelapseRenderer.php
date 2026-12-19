<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use League\Flysystem\Filesystem;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\OnlineTimelapseVideo;
use SpeedPuzzling\Web\Exceptions\OnlineTimelapseRenderFailed;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Value\OnlineTimelapseComposition;
use SpeedPuzzling\Web\Value\OnlineTimelapseRenderJob;
use SpeedPuzzling\Web\Value\OnlineTimelapseRendered;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Makes one time-lapse video (docs/features/online-competitions/venue.md §5 "As built: G, pull request 2") - in the
 * time-lapse worker only (RenderOnlineTimelapseHandler on the `timelapse` transport), never in a request:
 * 1. the run's chunks from the own bucket into a work directory of this attempt's own (`msp-timelapse-<id>-<claim token>`:
 *    a stale attempt still alive never shares it with the next one), streamed to files - a 2-hour run is ~290 MB; all of
 *    them within DOWNLOAD_BUDGET_SECONDS, else `timeout`;
 * 2. our logo (public/img) and the event's (the site's bucket; a missing, unreadable, SVG, larger than EVENT_LOGO_MAX_BYTES
 *    or EVENT_LOGO_MAX_SIDE logo = ours alone);
 * 3. OnlineTimelapseComposer's frames, subtitles and arguments, then ffmpeg (OnlineTimelapseFfmpeg) with
 *    FFMPEG_TIMEOUT_SECONDS and `ONLINE_TIMELAPSE_THREADS` encoder threads (the worker's CPUs);
 * 4. the MP4 into the own bucket under the job's key (the attempt's own - OnlineTimelapseVideo::$claimToken).
 * The work directory goes in every case; those of attempts that died are swept first (sweepAbandonedWorkDirectories()).
 * A failure is an OnlineTimelapseRenderFailed with a short reason.
 *
 * Measured (venue.md §5 "Rendering - measured"): see the doc for the seconds per video; the timeout is far above them.
 */
final readonly class OnlineTimelapseRenderer
{
    // ffmpeg's limit for one video: the 2-hour benchmark is far below (venue.md §5) - a hung encode is ended here
    public const int FFMPEG_TIMEOUT_SECONDS = 900;
    // The run's chunks (at most OnlineEntryQuota::MAX_TIMELAPSE_BYTES_PER_ENTRY, 1 GB) - checked after every chunk
    public const int DOWNLOAD_BUDGET_SECONDS = 600;
    // The MP4 back (a 2-hour run's is ~25 MB, venue.md §5) - not enforced: the store client's timeouts
    public const int UPLOAD_ALLOWANCE_SECONDS = 300;
    // One attempt at worst - OnlineTimelapseVideo::STALE_AFTER_SECONDS is twice this
    public const int WORST_CASE_SECONDS = self::DOWNLOAD_BUDGET_SECONDS + self::FFMPEG_TIMEOUT_SECONDS + self::UPLOAD_ALLOWANCE_SECONDS;
    // The event's logo (an organiser's upload): above either = no event logo, before it is copied or read as an image
    public const int EVENT_LOGO_MAX_BYTES = 2 * 1024 * 1024;
    public const int EVENT_LOGO_MAX_SIDE = 4_096;
    public const string CONTENT_TYPE = 'video/mp4';
    public const string OUR_LOGO = '/public/img/speedpuzzling-logo.png';
    private const array LOGO_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp'];

    public function __construct(
        private OnlineMediaStorage $onlineMediaStorage,
        private OnlineTimelapseComposer $composer,
        private OnlineTimelapseFfmpeg $ffmpeg,
        private Filesystem $filesystem,
        private LoggerInterface $logger,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDirectory,
        #[Autowire(env: 'int:ONLINE_TIMELAPSE_THREADS')]
        private int $threads,
    ) {
    }

    /**
     * @throws OnlineTimelapseRenderFailed
     */
    public function render(OnlineTimelapseRenderJob $job): OnlineTimelapseRendered
    {
        $this->sweepAbandonedWorkDirectories();
                $workDirectory = $this->workDirectory($job->videoId . '-' . $job->claimToken);
        $downloadsStartedAt = hrtime(true);

        try {
            $chunks = [];

            foreach ($job->chunks as $index => $chunk) {
                if (hrtime(true) - $downloadsStartedAt > self::DOWNLOAD_BUDGET_SECONDS * 1_000_000_000) {
                    throw new OnlineTimelapseRenderFailed('timeout');
                }

                $path = sprintf('%s/chunk-%05d.mjpeg', $workDirectory, $index);

                try {
                    $this->onlineMediaStorage->downloadTo($chunk['store'], $chunk['key'], $path);
                } catch (\Throwable $e) {
                    throw new OnlineTimelapseRenderFailed('download', $e);
                }

                $chunks[] = ['path' => $path, 'manifest' => $chunk['manifest']];
            }

            $logos = [$this->projectDirectory . self::OUR_LOGO];
            $eventLogo = $this->eventLogo($job->eventLogo, $workDirectory);

            if ($eventLogo !== null) {
                $logos[] = $eventLogo;
            }

            $composition = $this->composeAndRun($workDirectory, $chunks, $job->runStartedAtMs, $job->finalMs(), $logos, $job->caption);

            try {
                $bytes = $this->onlineMediaStorage->storeFile(OnlineMediaStore::Dedicated, $job->objectKey, $composition->outputPath, self::CONTENT_TYPE);
            } catch (\Throwable $e) {
                throw new OnlineTimelapseRenderFailed('upload', $e);
            }

            return new OnlineTimelapseRendered(
                bytes: $bytes,
                frames: $composition->frames,
                durationMs: $composition->durationMs,
                width: $composition->width,
                height: $composition->height,
            );
        } finally {
            self::remove($workDirectory);
        }
    }

    /**
     * The composer and ffmpeg on local chunk files - render() and the benchmark (OnlineTimelapseBenchmarkCommand)
     *
     * @param list<array{path: string, manifest: list<array{offset: int, length: int, captureMs: int|float}>}> $chunks
     * @param list<string> $logos
     *
     * @throws OnlineTimelapseRenderFailed
     */
    public function composeAndRun(string $workDirectory, array $chunks, int $runStartedAtMs, null|int $finalMs, array $logos, string $caption): OnlineTimelapseComposition
    {
        $composition = $this->composer->compose($workDirectory, $chunks, $runStartedAtMs, $finalMs, $logos, $caption, $this->threads);
        $this->ffmpeg->run($composition->arguments, $workDirectory, self::FFMPEG_TIMEOUT_SECONDS);

        if (!is_file($composition->outputPath) || (int) filesize($composition->outputPath) === 0) {
            throw new OnlineTimelapseRenderFailed('ffmpeg');
        }

        return $composition;
    }

    public function threads(): int
    {
        return max(1, $this->threads);
    }

    /**
     * A fresh, empty directory of this video's own
     *
     * @throws OnlineTimelapseRenderFailed
     */
    public function workDirectory(string $name): string
    {
        $directory = sprintf('%s/msp-timelapse-%s', rtrim(sys_get_temp_dir(), '/'), preg_replace('/[^a-z0-9-]/', '', strtolower($name)));
        self::remove($directory);

        if (!@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new OnlineTimelapseRenderFailed('work_directory');
        }

        return $directory;
    }

    /**
     * Work directories of attempts that died (a killed worker never cleans up, and every attempt has its own - up to
     * ~1.6 GB each): any `msp-timelapse-*` untouched for OnlineTimelapseVideo::STALE_AFTER_SECONDS - an attempt's worst
     * case is half of it, so none of them is still in use. By age only, never by a video's id.
     */
    public function sweepAbandonedWorkDirectories(): void
    {
        $before = time() - OnlineTimelapseVideo::STALE_AFTER_SECONDS; // @phpstan-ignore clock.systemTime (compared with the directories' modification times - the file system's real clock, no stored moment)

        foreach (glob(rtrim(sys_get_temp_dir(), '/') . '/msp-timelapse-*', GLOB_ONLYDIR) ?: [] as $directory) {
            $modifiedAt = @filemtime($directory);

            if ($modifiedAt !== false && $modifiedAt < $before) {
                $this->logger->info('An abandoned time-lapse work directory was removed', ['directory' => basename($directory)]);
                self::remove($directory);
            }
        }
    }

    public static function remove(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $file) {
            if ($file !== '.' && $file !== '..') {
                @unlink($directory . '/' . $file);
            }
        }

        @rmdir($directory);
    }

    private function eventLogo(null|string $path, string $workDirectory): null|string
    {
        $extension = $path === null ? '' : strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if ($path === null || !in_array($extension, self::LOGO_EXTENSIONS, true)) {
            return null;
        }

        $target = $workDirectory . '/event-logo.' . $extension;

        try {
            if ($this->filesystem->fileSize($path) > self::EVENT_LOGO_MAX_BYTES) {
                $this->logger->info('The event logo is too large for a time-lapse - our logo alone', ['logo' => $path]);

                return null;
            }

            $stream = $this->filesystem->readStream($path);
            $file = fopen($target, 'wb');

            if ($file === false) {
                return null;
            }

            // Never more than the cap, whatever the store's size said
            $copied = stream_copy_to_stream($stream, $file, self::EVENT_LOGO_MAX_BYTES + 1);
            fclose($file);

            if (is_resource($stream)) {
                fclose($stream);
            }
        } catch (\Throwable $e) {
            // The video goes on with our logo alone
            $this->logger->info('The event logo for a time-lapse could not be read', ['exception' => $e]);

            return null;
        }

        if ($copied === false || $copied > self::EVENT_LOGO_MAX_BYTES) {
            $this->logger->info('The event logo is too large for a time-lapse - our logo alone', ['logo' => $path]);

            return null;
        }

        // Only the header is read: a logo of 30,000 px a side is refused before ffmpeg would decode it
        $size = @getimagesize($target);

        if ($size === false) {
            return null;
        }

        if ($size[0] > self::EVENT_LOGO_MAX_SIDE || $size[1] > self::EVENT_LOGO_MAX_SIDE) {
            $this->logger->info('The event logo is too large for a time-lapse - our logo alone', ['logo' => $path, 'width' => $size[0], 'height' => $size[1]]);

            return null;
        }

        return $target;
    }
}
