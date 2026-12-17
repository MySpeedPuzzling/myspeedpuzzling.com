<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventWizard\GetReady;

use SpeedPuzzling\Web\Results\GetReadyFacts;
use SpeedPuzzling\Web\Results\GetReadyRow;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundStartPage;

/**
 * "On the day: start the round with Start timer" - an online event whose first round using online timing has a
 * stopwatch nobody has started or scheduled yet. Links that round's stopwatch page, where "Start timer"
 * leads (docs/features/online-competitions/join-link.md "As built: Start timer where organisers look"). Without a tick.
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
            route: OnlineRoundStartPage::ROUTE,
            routeParameters: ['roundId' => $onlineRound->roundId],
            linkKey: 'event_wizard.get_ready.link.stopwatch',
        );
    }
}
