<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Make the time-lapse video of one run (venue.md §5) - on the `timelapse` transport only, consumed by the time-lapse
 * worker of its own (`messenger:consume timelapse`), never `async`: ffmpeg runs for seconds to a minute. Outside a
 * transaction: it claims (ClaimOnlineTimelapseRender), renders, and records (RecordOnlineTimelapseRendered /
 * RecordOnlineTimelapseRenderFailed) through messages of its own. Sent twice (two triggers) = rendered once.
 */
readonly final class RenderOnlineTimelapse implements HandledOutsideTransaction
{
    public function __construct(
        public string $onlineEntryId,
        public int $runStartedAtMs,
    ) {
    }
}
