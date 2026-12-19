<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The time-lapse worker takes a run's video (RenderOnlineTimelapseHandler) - answers an OnlineTimelapseRenderJob, or
 * null when there is nothing to do (made, being made, failed for good, nothing to make it of). Not routed: handled at
 * once, in its own transaction; `videoId` names a new row (a row taken again keeps its id).
 */
readonly final class ClaimOnlineTimelapseRender
{
    public function __construct(
        public string $onlineEntryId,
        public int $runStartedAtMs,
        public string $videoId,
    ) {
    }
}
