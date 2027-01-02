<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetSharedStopwatch;
use SpeedPuzzling\Web\Query\GetStopwatchParty;
use SpeedPuzzling\Web\Query\GetStopwatchPeople;
use SpeedPuzzling\Web\Results\SharedStopwatchView;
use SpeedPuzzling\Web\Value\StopwatchKind;

/**
 * What one clock on several phones looks like for one of the people in it
 */
readonly final class SharedStopwatchViews
{
    public function __construct(
        private GetSharedStopwatch $getSharedStopwatch,
        private GetStopwatchParty $getStopwatchParty,
        private GetStopwatchPeople $getStopwatchPeople,
        private SharedStopwatchAnswer $answer,
    ) {
    }

    /**
     * The clock with its mark is read first: a change in between is drawn once more, never missed
     *
     * @return null|SharedStopwatchView null: they are not in it
     */
    public function ofPlayer(string $stopwatchId, string $playerId, string $userId): null|SharedStopwatchView
    {
        $state = $this->getSharedStopwatch->state($stopwatchId, $userId);
        $members = $state === null ? [] : $this->getStopwatchParty->members($stopwatchId, $playerId, StopwatchKind::Together);

        if ($state === null || $members === []) {
            return null;
        }

        $owner = $members[0];

        return new SharedStopwatchView(
            state: $state,
            clock: $this->answer->clock($state),
            members: $members,
            savedOnlyBy: $owner->isViewer || $this->getStopwatchPeople->groupWithout($stopwatchId, $playerId) !== null ? null : $owner->name,
        );
    }
}
