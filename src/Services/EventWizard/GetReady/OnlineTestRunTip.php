<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventWizard\GetReady;

use SpeedPuzzling\Web\Results\GetReadyFacts;
use SpeedPuzzling\Web\Results\GetReadyRow;

/**
 * "Do a test run" (docs/features/online-competitions/join-link.md §3.6, D2): open your own join link on a phone, start
 * the round "in 10 s", tap Finished, then Reset - while the join link is on and the planned start of the first round
 * using online timing lies ahead (a test run after it would reset the real one). Links that round's stopwatch page, which has both
 * "Start in 10 s" and Reset. Without a tick. With a secret puzzle in a round its note says to press "Test start" instead
 * - the puzzle stays secret (StopwatchTestRunTip then stays away - one test run in the list).
 */
readonly final class OnlineTestRunTip implements GetReadyItem
{
    public function order(): int
    {
        return 82;
    }

    /**
     * The row exists: the join link is on and the planned start of the first round using online timing lies ahead
     */
    public static function applies(GetReadyFacts $facts): bool
    {
        $onlineRound = $facts->firstOnlineRound();

        // A join link exists only for an online event (EnableOnlineJoin refuses otherwise - an edition by its series, so
        // the event's own is_online is not asked). Kept during the test run itself (its clock runs, then Reset) - gone
        // once the round's planned start passed
        return $facts->onlineJoinToken !== null && $onlineRound !== null && $onlineRound->startsAt > $facts->now;
    }

    public function row(GetReadyFacts $facts): null|GetReadyRow
    {
        $onlineRound = $facts->firstOnlineRound();

        if ($onlineRound === null || self::applies($facts) === false) {
            return null;
        }

        return new GetReadyRow(
            key: 'online_test_run',
            labelKey: 'event_wizard.get_ready.online_test_run',
            done: null,
            route: 'manage_round_stopwatch',
            routeParameters: ['roundId' => $onlineRound->roundId],
            linkKey: 'event_wizard.get_ready.link.stopwatch',
            noteKey: $facts->hasSecretPuzzles() ? 'event_wizard.get_ready.online_test_run_note_secret' : 'event_wizard.get_ready.online_test_run_note',
        );
    }
}
