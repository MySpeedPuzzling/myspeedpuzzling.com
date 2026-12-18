<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Exceptions\OnlineTimelapseRenderFailed;

/**
 * Runs ffmpeg for a time-lapse video (venue.md §5) - the seam tests replace (FakeOnlineTimelapseFfmpeg): CI's image has
 * no ffmpeg, the production image has it (Dockerfile).
 */
interface OnlineTimelapseFfmpeg
{
    /**
     * @param list<string> $arguments
     *
     * @throws OnlineTimelapseRenderFailed `ffmpeg` (it failed), `timeout`
     */
    public function run(array $arguments, string $workDirectory, int $timeoutSeconds): void;

    /**
     * Is there an ffmpeg to run (the binary found)
     */
    public function isAvailable(): bool;
}
