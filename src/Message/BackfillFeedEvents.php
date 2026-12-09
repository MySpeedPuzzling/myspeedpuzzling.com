<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * One UTC day of Home's feed log written from history (`myspeedpuzzling:feed:backfill`), on the `imports` queue
 */
readonly final class BackfillFeedEvents
{
    public function __construct(
        // Y-m-d, UTC
        public string $day,
    ) {
    }
}
