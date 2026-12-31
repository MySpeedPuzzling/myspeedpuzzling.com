<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveCard;

use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Query\GetStopwatch;
use SpeedPuzzling\Web\Results\StopwatchDetail;
use SpeedPuzzling\Web\Value\StopwatchStatus;

/**
 * "May this player open this stopwatch?" - the only place that is asked for the lock screen: when a phone registers a card's
 * token (from the page and from the app itself) and again when a push goes out. The rule is not ours: GetStopwatch::byId() with a
 * player's id, the read side of Stopwatch::isUsedBy().
 */
final readonly class StopwatchCardAccess
{
    public function __construct(
        private GetStopwatch $getStopwatch,
    ) {
    }

    /**
     * @return null|StopwatchDetail null also for one that is saved, reset or deleted: it has no card any more
     */
    public function openStopwatch(string $stopwatchId, string $playerId): null|StopwatchDetail
    {
        try {
            $stopwatch = $this->getStopwatch->byId($stopwatchId, $playerId);
        } catch (StopwatchNotFound) {
            return null;
        }

        return in_array($stopwatch->status, [StopwatchStatus::Running, StopwatchStatus::Paused], true) ? $stopwatch : null;
    }
}
