<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A time-lapse video in the own bucket (OnlineTimelapseRenderer::render())
 */
final readonly class OnlineTimelapseRendered
{
    public function __construct(
        public int $bytes,
        public int $frames,
        public int $durationMs,
        public int $width,
        public int $height,
    ) {
    }
}
