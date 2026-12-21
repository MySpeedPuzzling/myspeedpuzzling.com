<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The places ("5th of 17") of one UTC day of Home's finish rows worked out again
 * (`myspeedpuzzling:feed:recalculate-places`), after the rule of who counts changed - on the `imports` queue
 */
readonly final class RecalculateFeedPlaces
{
    public function __construct(
        // Y-m-d, UTC
        public string $day,
    ) {
    }
}
