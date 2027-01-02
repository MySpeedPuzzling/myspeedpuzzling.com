<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\UuidInterface;

/**
 * A tap on a clock several phones share
 */
readonly final class StopwatchTap
{
    public function __construct(
        // Made by the phone, so that the same tap sent twice is one
        public UuidInterface $id,
        // The last tap its phone knew of when this one was made, null: none yet
        public null|UuidInterface $madeOn,
        public StopwatchTapAction $action,
        // The moment of the tap by the server's clock
        public int $atMs,
        // What the phone showed at a Stop
        public null|int $shownTotalMs = null,
    ) {
    }
}
