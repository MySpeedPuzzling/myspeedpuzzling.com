<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Copy the feed counters from Redis into feed_daily_stats (`myspeedpuzzling:feed:snapshot-stats`, daily on lily) -
 * docs/features/home-feed/ranking.md. Not routed: the command prints what it stored.
 */
readonly final class SnapshotFeedStats
{
    public function __construct(
        // UTC days back from today, today included (the counters keep 3)
        public int $days = 2,
    ) {
    }
}
