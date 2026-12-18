<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What OnlineTimelapseComposer wrote for one video: ffmpeg's arguments (run in `workDirectory`), where the MP4 comes out,
 * and what it will be - pictures, length with the held last frame, size.
 */
final readonly class OnlineTimelapseComposition
{
    /**
     * @param list<string> $arguments
     */
    public function __construct(
        public array $arguments,
        public string $workDirectory,
        public string $outputPath,
        public int $frames,
        public int $durationMs,
        public int $width,
        public int $height,
    ) {
    }
}
