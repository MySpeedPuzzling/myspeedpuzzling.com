<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\StopwatchTapAction;

/**
 * Start, Stop or Continue by anybody in a stopwatch with one clock on several phones (StopwatchKind::Together)
 */
readonly final class TapSharedStopwatch
{
    public function __construct(
        public UuidInterface $stopwatchId,
        public string $userId,
        public UuidInterface $tapId,
        // The last tap the phone knew of
        public null|UuidInterface $madeOn,
        public StopwatchTapAction $action,
        // By the server's clock, as far as the phone knows it. Null: it has never heard it, $agoMs counts
        public null|int $atMs,
        public int $agoMs = 0,
        public null|int $shownTotalMs = null,
    ) {
    }
}
