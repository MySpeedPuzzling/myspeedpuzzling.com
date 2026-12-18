<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A time-lapse video could not be made (RenderOnlineTimelapseHandler) - recorded with its short reason, never retried by
 * the transport - only for the attempt holding the claim (`claimToken`), a stale one's failure changes nothing. Not routed: handled at once, in its own transaction.
 */
readonly final class RecordOnlineTimelapseRenderFailed
{
    public function __construct(
        public string $videoId,
        public string $claimToken,
        public string $reason,
    ) {
    }
}
