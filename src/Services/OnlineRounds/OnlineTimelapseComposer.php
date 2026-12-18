<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SpeedPuzzling\Web\Exceptions\OnlineTimelapseRenderFailed;
use SpeedPuzzling\Web\Value\OnlineTimelapseComposition;

/**
 * What ffmpeg gets for one time-lapse video (docs/features/online-competitions/venue.md §5 "As built: G, pull request 2"),
 * written into a work directory - no request, no process:
 * - `frames.mjpeg`: every usable picture of the run's chunks, one after another, in the order they were taken. A chunk
 *   is the phone's JPEGs back to back with its manifest [{offset, length, captureMs}]; a frame is taken by its manifest
 *   entry only when it is a whole JPEG (starts FFD8, ends FFD9) and later than the frame before it - a broken or
 *   repeated picture is left out with its clock line, so the clock never slips. The bytes come from a phone (a possibly
 *   hostile client): ffmpeg reads them only as MJPEG (`-f mjpeg`, never probed) from a local file (`-protocol_whitelist file`).
 *   **Bounded against a hostile chunk** (venue.md §5 "Limits of a hostile chunk"): a manifest's slices must follow one
 *   another inside the downloaded file (an overlapping or out-of-range slice is left out - so every byte of a chunk is
 *   read once at most, never 300 times), a picture is at most MAX_FRAME_SIDE px a side and MAX_FRAME_PIXELS, all
 *   pictures of a run have one size (either way round: a phone turned mid-run keeps its pictures), and frames.mjpeg
 *   holds at most MAX_FRAMES_BYTES - beyond it the video fails as `too_large` (recorded, never retried). Pictures left
 *   out are counted in one info log per video; one bad picture never fails the video.
 * - `clock.ass`: the round's clock on every frame (its own moment minus the run's start - skipped beats and missing chunks
 *   keep the true time), then the last frame held HOLD_SECONDS with the final time and the caption (event · round).
 *   Subtitles by libass (DejaVu Sans, in the image) - nothing of the text is ever parsed as a filter option.
 * - the arguments: one picture = one frame at FPS (2 hours = 2,400 pictures = 80 s of video), every frame scaled into
 *   the run's size (landscape 1280 × 720, or portrait 720 × 1280 when most pictures are portrait - a phone turned
 *   mid-run gets black bars, never a stretched picture), the logos at the top corners, H.264 (`libx264`, PRESET, CRF,
 *   yuv420p - every browser plays it) with `+faststart`, so a signed link starts playing before it is all downloaded.
 */
final readonly class OnlineTimelapseComposer
{
    public const int FPS = 30;
    public const int HOLD_SECONDS = 3;
    public const string PRESET = 'veryfast';
    public const int CRF = 26;
    public const string FRAMES_FILE = 'frames.mjpeg';
    public const string SUBTITLES_FILE = 'clock.ass';
    public const string OUTPUT_FILE = 'timelapse.mp4';
    // A run of 10 hours - far above any round (600 chunks of 20 is the entry's cap)
    public const int MAX_FRAMES = 12_000;
    // A picture's bytes (the phone's 1280 × 720 JPEG is ~120 kB)
    public const int MAX_FRAME_BYTES = 8 * 1024 * 1024;
    // Full HD either way round at most (the phone takes 1280 × 720) - what one decoded frame may cost ffmpeg
    public const int MAX_FRAME_SIDE = 1_920;
    public const int MAX_FRAME_PIXELS = 2_100_000;
    // frames.mjpeg at most: a 2-hour run is ~290 MB (venue.md §5 "Rendering - measured")
    public const int MAX_FRAMES_BYTES = 600 * 1024 * 1024;
    // Not one allocation of ffmpeg above it (`-max_alloc`): a decoded Full HD frame is ~3 MB, a crafted JPEG header
    // claiming 65,535 × 65,535 px is refused instead of taking the worker's memory
    public const int FFMPEG_MAX_ALLOC_BYTES = 128 * 1024 * 1024;

    public function __construct(
        private LoggerInterface $logger = new NullLogger(),
        private int $maxFramesBytes = self::MAX_FRAMES_BYTES,
    ) {
    }

    /**
     * @param list<array{path: string, manifest: list<array{offset: int, length: int, captureMs: int|float}>}> $chunks the run's chunks in the order they were taken
     * @param list<string> $logos image files (PNG / JPEG / WebP): the first at the top left, the second at the top right
     *
     * @throws OnlineTimelapseRenderFailed no usable picture (`no_pictures`), more than MAX_FRAMES_BYTES of them (`too_large`)
     */
    public function compose(
        string $workDirectory,
        array $chunks,
        int $runStartedAtMs,
        null|int $finalMs,
        array $logos,
        string $caption,
        int $threads,
    ): OnlineTimelapseComposition {
        $framesPath = $workDirectory . '/' . self::FRAMES_FILE;
        $frames = fopen($framesPath, 'wb');

        if ($frames === false) {
            throw new OnlineTimelapseRenderFailed('work_directory');
        }

        /** @var list<int> $moments */
        $moments = [];
        $portrait = 0;
        $lastMs = null;
        $written = 0;
        // The run's one picture size, the shorter side first (either way round is the same size)
        $runSize = null;
        /** @var array{slice: int, picture: int, dimensions: int, size: int} $leftOut */
        $leftOut = ['slice' => 0, 'picture' => 0, 'dimensions' => 0, 'size' => 0];

        try {
            foreach ($chunks as $chunk) {
                $fileBytes = @filesize($chunk['path']);
                $handle = $fileBytes === false ? false : fopen($chunk['path'], 'rb');

                if ($fileBytes === false || $handle === false) {
                    continue;
                }

                // Where the next slice may start: slices follow one another, each byte is read once at most
                $nextOffset = 0;

                try {
                    foreach ($chunk['manifest'] as $entry) {
                        if (count($moments) >= self::MAX_FRAMES) {
                            break 2;
                        }

                        // Overlapping, out of the file or of a size no picture has (no `offset + length`: it may overflow)
                        if (
                            $entry['offset'] < $nextOffset
                            || $entry['length'] < 4
                            || $entry['length'] > self::MAX_FRAME_BYTES
                            || $entry['length'] > $fileBytes - $entry['offset']
                        ) {
                            $leftOut['slice']++;

                            continue;
                        }

                        $nextOffset = $entry['offset'] + $entry['length'];
                        $captureMs = (int) round($entry['captureMs']);

                        if (($lastMs !== null && $captureMs <= $lastMs) || $captureMs < $runStartedAtMs) {
                            continue;
                        }

                        if (fseek($handle, $entry['offset']) !== 0) {
                            continue;
                        }

                        $bytes = fread($handle, $entry['length']);

                        if (!is_string($bytes) || strlen($bytes) !== $entry['length'] || !str_starts_with($bytes, "\xFF\xD8") || !str_ends_with($bytes, "\xFF\xD9")) {
                            $leftOut['picture']++;

                            continue;
                        }

                        $size = @getimagesizefromstring($bytes);

                        if ($size === false || $size[0] < 1 || $size[1] < 1) {
                            $leftOut['picture']++;

                            continue;
                        }

                        if ($size[0] > self::MAX_FRAME_SIDE || $size[1] > self::MAX_FRAME_SIDE || $size[0] * $size[1] > self::MAX_FRAME_PIXELS) {
                            $leftOut['dimensions']++;

                            continue;
                        }

                        $pictureSize = [min($size[0], $size[1]), max($size[0], $size[1])];
                        $runSize ??= $pictureSize;

                        if ($pictureSize !== $runSize) {
                            $leftOut['size']++;

                            continue;
                        }

                        if ($written + strlen($bytes) > $this->maxFramesBytes) {
                            throw new OnlineTimelapseRenderFailed('too_large');
                        }

                        if ($size[1] > $size[0]) {
                            $portrait++;
                        }

                        fwrite($frames, $bytes);
                        $written += strlen($bytes);
                        $moments[] = $captureMs;
                        $lastMs = $captureMs;
                    }
                } finally {
                    fclose($handle);
                }
            }
        } finally {
            fclose($frames);
        }

        if (array_sum($leftOut) > 0) {
            // A broken phone or a hostile client - the video is made of the rest (counts only: no path, key or name)
            $this->logger->info('Pictures were left out of a time-lapse video', [
                'left_out' => $leftOut,
                'frames' => count($moments),
                'run_size' => $runSize === null ? null : implode('x', $runSize),
            ]);
        }

        if ($moments === []) {
            throw new OnlineTimelapseRenderFailed('no_pictures');
        }

        [$width, $height] = $portrait * 2 > count($moments) ? [720, 1280] : [1280, 720];

        file_put_contents(
            $workDirectory . '/' . self::SUBTITLES_FILE,
            self::subtitles($moments, $runStartedAtMs, $finalMs, $caption, $width, $height),
        );

        $logos = array_slice(array_values(array_filter($logos, is_file(...))), 0, 2);
        $arguments = ['-hide_banner', '-nostdin', '-loglevel', 'error', '-max_alloc', (string) self::FFMPEG_MAX_ALLOC_BYTES, '-y'];
        $arguments = [...$arguments, '-protocol_whitelist', 'file', '-f', 'mjpeg', '-framerate', (string) self::FPS, '-i', self::FRAMES_FILE];

        foreach ($logos as $logo) {
            $arguments = [...$arguments, '-protocol_whitelist', 'file', '-f', 'image2', '-i', $logo];
        }

        $arguments = [
            ...$arguments,
            '-filter_complex', self::filterGraph($width, $height, count($logos)),
            '-map', '[out]',
            '-an',
            '-c:v', 'libx264',
            '-preset', self::PRESET,
            '-crf', (string) self::CRF,
            '-pix_fmt', 'yuv420p',
            '-r', (string) self::FPS,
            '-threads', (string) max(1, $threads),
            '-movflags', '+faststart',
            self::OUTPUT_FILE,
        ];

        return new OnlineTimelapseComposition(
            arguments: $arguments,
            workDirectory: $workDirectory,
            outputPath: $workDirectory . '/' . self::OUTPUT_FILE,
            frames: count($moments),
            durationMs: (int) round(count($moments) * 1000 / self::FPS) + self::HOLD_SECONDS * 1000,
            width: $width,
            height: $height,
        );
    }

    /**
     * `H:MM:SS` from an hour on, else `M:SS` - the round clock's look
     */
    public static function clockText(int $milliseconds): string
    {
        $seconds = intdiv(max(0, $milliseconds), 1000);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $hours > 0
            ? sprintf('%d:%02d:%02d', $hours, $minutes, $seconds % 60)
            : sprintf('%d:%02d', $minutes, $seconds % 60);
    }

    private static function filterGraph(int $width, int $height, int $logos): string
    {
        $logoHeight = (int) round(min($width, $height) * 0.11);
        $margin = (int) round(min($width, $height) * 0.035);

        $graph = sprintf(
            '[0:v]scale=%1$d:%2$d:force_original_aspect_ratio=decrease,pad=%1$d:%2$d:(ow-iw)/2:(oh-ih)/2:color=black,setsar=1,tpad=stop_mode=clone:stop_duration=%3$d[v0]',
            $width,
            $height,
            self::HOLD_SECONDS,
        );

        for ($logo = 1; $logo <= $logos; $logo++) {
            $x = $logo === 1 ? (string) $margin : sprintf('W-w-%d', $margin);
            $graph .= sprintf(
                ';[%1$d:v]scale=-1:%2$d,format=rgba[l%1$d];[v%3$d][l%1$d]overlay=x=%4$s:y=%5$d:eof_action=repeat[v%1$d]',
                $logo,
                $logoHeight,
                $logo - 1,
                $x,
                $margin,
            );
        }

        return $graph . sprintf(';[v%d]ass=%s,format=yuv420p[out]', $logos, self::SUBTITLES_FILE);
    }

    /**
     * @param list<int> $moments
     */
    private static function subtitles(array $moments, int $runStartedAtMs, null|int $finalMs, string $caption, int $width, int $height): string
    {
        $short = min($width, $height);
        $clockSize = (int) round($short * 0.075);
        $finalSize = (int) round($short * 0.14);
        $captionSize = (int) round($short * 0.045);
        $margin = (int) round($short * 0.035);

        $lines = [
            '[Script Info]',
            'ScriptType: v4.00+',
            sprintf('PlayResX: %d', $width),
            sprintf('PlayResY: %d', $height),
            'WrapStyle: 2',
            'ScaledBorderAndShadow: yes',
            '',
            '[V4+ Styles]',
            'Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding',
            // Bottom left, white on a dark box (BorderStyle 3)
            sprintf('Style: Clock,DejaVu Sans,%d,&H00FFFFFF,&H00FFFFFF,&H90000000,&H90000000,-1,0,0,0,100,100,0,0,3,%d,0,1,%d,%d,%d,1', $clockSize, (int) round($clockSize * 0.18), $margin, $margin, $margin),
            sprintf('Style: Final,DejaVu Sans,%d,&H00FFFFFF,&H00FFFFFF,&H80000000,&H80000000,-1,0,0,0,100,100,0,0,3,%d,0,5,%d,%d,%d,1', $finalSize, (int) round($finalSize * 0.15), $margin, $margin, $margin),
            sprintf('Style: Caption,DejaVu Sans,%d,&H00FFFFFF,&H00FFFFFF,&H80000000,&H80000000,0,0,0,0,100,100,0,0,3,%d,0,2,%d,%d,%d,1', $captionSize, (int) round($captionSize * 0.2), $margin, $margin, $margin),
            '',
            '[Events]',
            'Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text',
        ];

        $count = count($moments);

        foreach ($moments as $index => $momentMs) {
            $lines[] = sprintf(
                'Dialogue: 0,%s,%s,Clock,,0,0,0,,%s',
                self::assTime(intdiv($index * 100, self::FPS)),
                self::assTime(intdiv(($index + 1) * 100, self::FPS)),
                self::clockText($momentMs - $runStartedAtMs),
            );
        }

        $holdStart = intdiv($count * 100, self::FPS);
        $holdEnd = $holdStart + self::HOLD_SECONDS * 100 + 10;

        if ($finalMs !== null) {
            $lines[] = sprintf('Dialogue: 1,%s,%s,Final,,0,0,0,,%s', self::assTime($holdStart), self::assTime($holdEnd), self::clockText($finalMs));
        } else {
            // No final time (not finished, time-up): the clock of the last picture stays
            $lines[] = sprintf('Dialogue: 0,%s,%s,Clock,,0,0,0,,%s', self::assTime($holdStart), self::assTime($holdEnd), self::clockText($moments[$count - 1] - $runStartedAtMs));
        }

        $caption = self::plainText($caption);

        if ($caption !== '') {
            $lines[] = sprintf('Dialogue: 1,%s,%s,Caption,,0,0,0,,%s', self::assTime($holdStart), self::assTime($holdEnd), $caption);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Centiseconds as `H:MM:SS.cc`
     */
    private static function assTime(int $centiseconds): string
    {
        $seconds = intdiv($centiseconds, 100);

        return sprintf('%d:%02d:%02d.%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60, $centiseconds % 100);
    }

    /**
     * An organiser's text as plain ASS text: no override block (`{…}`), no escape (`\N`…), one line, at most 90 characters
     */
    private static function plainText(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F{}\\\\]+/u', ' ', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > 90 ? rtrim(mb_substr($text, 0, 89)) . '…' : $text;
    }
}
