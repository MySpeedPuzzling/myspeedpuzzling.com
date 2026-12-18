<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The MP4 is in the own bucket (RenderOnlineTimelapseHandler): its media row, the video ready, "Your time-lapse is
 * ready" (venue.md §5). Answers whether the video is kept - false when its row went meanwhile (withdrawal, the switch
 * off, the account deleted) or another attempt holds the claim now (a stale attempt still alive after a re-claim): the
 * worker then deletes its object. Not routed: handled at once, in its own transaction.
 */
readonly final class RecordOnlineTimelapseRendered
{
    public function __construct(
        public string $videoId,
        public string $claimToken,
        public string $objectKey,
        public int $bytes,
        public int $frames,
        public int $durationMs,
    ) {
    }
}
