<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveCard;

use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Query\GetStopwatch;
use SpeedPuzzling\Web\Results\StopwatchDetail;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchStatus;

/**
 * "May this player open this stopwatch?" - the only place that is asked for the lock screen: when a phone registers a card's
 * token (from the page and from the app itself) and again when a push goes out. The rule is not ours: GetStopwatch::usedBy(),
 * the read side of StopwatchUsers.
 */
final readonly class StopwatchCardAccess
{
    public function __construct(
        private GetStopwatch $getStopwatch,
        private LiveCardPushSwitch $pushSwitch,
    ) {
    }

    /**
     * May this stopwatch have a card on a phone now? Asked for the page and for a phone's token alike. One clock on several phones is
     * stopped by somebody else, and a locked phone hears of that only by a push: without our pushes its card would count on for hours
     * after the table has stopped, which is worse than no card (lock-screen.md "One clock on several phones")
     */
    public function mayHaveCard(StopwatchDetail $stopwatch): bool
    {
        return $stopwatch->kind !== StopwatchKind::Together || $this->pushSwitch->isOn;
    }

    /**
     * @return null|StopwatchDetail null also for one that is saved, reset or deleted: it has no card any more
     */
    public function openStopwatch(string $stopwatchId, string $playerId): null|StopwatchDetail
    {
        try {
            $stopwatch = $this->getStopwatch->usedBy($stopwatchId, $playerId);
        } catch (StopwatchNotFound) {
            return null;
        }

        if ($this->mayHaveCard($stopwatch) === false) {
            return null;
        }

        return in_array($stopwatch->status, [StopwatchStatus::Running, StopwatchStatus::Paused], true) ? $stopwatch : null;
    }
}
