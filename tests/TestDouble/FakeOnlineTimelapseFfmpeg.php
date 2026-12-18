<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use SpeedPuzzling\Web\Exceptions\OnlineTimelapseRenderFailed;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseComposer;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseFfmpeg;

/**
 * ffmpeg for the tests (CI's image has none): writes a small stand-in MP4 where the real one would, records every run
 * (its arguments and what the work directory held - the frames file and the subtitles), and fails on request
 * (failWith()). The real encode is OnlineTimelapseFfmpegSmokeTest's, where ffmpeg exists.
 */
final class FakeOnlineTimelapseFfmpeg implements OnlineTimelapseFfmpeg
{
    public const string VIDEO = "\x00\x00\x00\x18ftypmp42fake time-lapse";

    /** @var list<array{arguments: list<string>, frames: int, subtitles: string}> */
    public array $runs = [];

    public null|string $failure = null;

    /** @var null|\Closure(): void what happens elsewhere while ffmpeg runs (a withdrawal) */
    public null|\Closure $meanwhile = null;

    public function run(array $arguments, string $workDirectory, int $timeoutSeconds): void
    {
        $frames = (string) @file_get_contents($workDirectory . '/' . OnlineTimelapseComposer::FRAMES_FILE);

        $this->runs[] = [
            'arguments' => $arguments,
            'frames' => substr_count($frames, "\xFF\xD9"),
            'subtitles' => (string) @file_get_contents($workDirectory . '/' . OnlineTimelapseComposer::SUBTITLES_FILE),
        ];

        if ($this->meanwhile !== null) {
            ($this->meanwhile)();
        }

        if ($this->failure !== null) {
            throw new OnlineTimelapseRenderFailed($this->failure);
        }

        file_put_contents($workDirectory . '/' . OnlineTimelapseComposer::OUTPUT_FILE, self::VIDEO);
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function failWith(null|string $reason): void
    {
        $this->failure = $reason;
    }

    public function reset(): void
    {
        $this->runs = [];
        $this->failure = null;
        $this->meanwhile = null;
    }
}
