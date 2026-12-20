<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use RuntimeException;

/**
 * A time-lapse video could not be made (docs/features/online-competitions/venue.md §5, RenderOnlineTimelapseHandler):
 * `reason` is short and fixed (it is stored on the video row and shown to nobody but the logs) - `no_pictures`,
 * `download`, `ffmpeg`, `timeout`, `upload`, `work_directory`. Never carries a path, a key or the person's name.
 */
final class OnlineTimelapseRenderFailed extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        null|\Throwable $previous = null,
    ) {
        parent::__construct('The time-lapse video could not be made: ' . $reason, 0, $previous);
    }
}
