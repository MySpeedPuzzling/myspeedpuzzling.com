<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventWizard\GetReady;

use SpeedPuzzling\Web\Results\GetReadyFacts;
use SpeedPuzzling\Web\Results\GetReadyRow;

/**
 * "On the day: start the round in the Control room" - an online event whose first round using online timing has a
 * stopwatch nobody has started or scheduled yet. Links that round's control room, where its "Start in 10 s" stands -
 * the page the host runs the round from (host quick wins 2026-12-21; before, the Round Stopwatch). Without a tick.
 */
readonly final class StartTimerTip implements GetReadyItem
{
    public function order(): int
    {
        return 85;
    }

    public function row(GetReadyFacts $facts): null|GetReadyRow
    {
        $onlineRound = $facts->firstOnlineRound();

        if ($facts->isOnline === false || $onlineRound === null) {
            return null;
        }

        // Started, scheduled ("Start at") or over: nothing left to tell - a test run's Reset brings the tip back
        if ($onlineRound->stopwatchStatus !== null) {
            return null;
        }

        return new GetReadyRow(
            key: 'start_timer',
            labelKey: 'event_wizard.get_ready.start_timer',
            done: null,
            route: 'online_control_room',
            routeParameters: ['roundId' => $onlineRound->roundId],
            // The page's own name (one name per page)
            linkKey: 'online_rounds.control.title',
        );
    }
}
