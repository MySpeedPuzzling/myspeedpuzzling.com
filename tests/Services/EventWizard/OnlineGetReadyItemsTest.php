<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\EventWizard;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\GetReadyFacts;
use SpeedPuzzling\Web\Results\GetReadyRoundFacts;
use SpeedPuzzling\Web\Services\EventWizard\GetReady\JoinLinkItem;
use SpeedPuzzling\Web\Services\EventWizard\GetReady\JudgesItem;
use SpeedPuzzling\Web\Services\EventWizard\GetReady\NameTagsItem;
use SpeedPuzzling\Web\Services\EventWizard\GetReady\OnlineTestRunTip;
use SpeedPuzzling\Web\Services\EventWizard\GetReady\StartTimerTip;
use SpeedPuzzling\Web\Services\EventWizard\GetReady\StopwatchTestRunTip;
use SpeedPuzzling\Web\Services\EventWizard\GetReady\TimerScreenTip;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;

/**
 * The "Get ready" rows of an online event (docs/features/online-competitions/join-link.md §3.6, D2): "Join link - share
 * it", "Do a test run" and "Start timer" - when they exist, when the first is done, where they link. For every
 * organiser (not toolkit). And what an online event never gets: judges to add, name tags, the hall's stopwatch display,
 * a second test run.
 */
final class OnlineGetReadyItemsTest extends TestCase
{
    private const string EVENT = '018d0000-0000-0000-0000-0000000000bb';
    private const string NOW = '2026-10-14 12:00:00';

    public function testJoinLinkOnlyWhileTheLinkIsOnForARoundUsingOnlineTiming(): void
    {
        $item = new JoinLinkItem();

        self::assertNull($item->row(self::facts(token: null, rounds: [self::round('r1', online: true)])));
        self::assertNull($item->row(self::facts(token: 'tok', rounds: [self::round('r1', online: false)])));

        $row = $item->row(self::facts(token: 'tok', rounds: [self::round('r0', online: false), self::round('r1', online: true)]));
        self::assertNotNull($row);
        self::assertFalse($row->done);
        self::assertSame('online_join_link', $row->copyRoute);
        self::assertSame(['token' => 'tok'], $row->copyRouteParameters);
        self::assertSame('online_round_settings', $row->route);
        self::assertSame(['roundId' => 'r1', '_fragment' => 'online-join-link'], $row->routeParameters);
        self::assertSame(['%count%' => 0], $row->noteParameters);

        $joined = $item->row(self::facts(token: 'tok', rounds: [self::round('r1', online: true)], joiners: 3));
        self::assertNotNull($joined);
        self::assertTrue($joined->done);
        self::assertSame(['%count%' => 3], $joined->noteParameters);
    }

    public function testTestRunTipUntilThePlannedStartOfTheFirstOnlineRound(): void
    {
        $item = new OnlineTestRunTip();

        self::assertNull($item->row(self::facts(token: null, rounds: [self::round('r1', online: true)])));

        $tip = $item->row(self::facts(token: 'tok', rounds: [self::round('r1', online: true)]));
        self::assertNotNull($tip);
        self::assertNull($tip->done);
        self::assertSame('manage_round_stopwatch', $tip->route);
        self::assertSame(['roundId' => 'r1'], $tip->routeParameters);

        self::assertNull($item->row(self::facts(token: 'tok', rounds: [self::round('r1', online: true, startsAt: '2026-10-14 11:00:00')])));
    }

    public function testTheTestRunNoteSaysToLeaveRevealUntickedForASecretPuzzle(): void
    {
        $tip = (new OnlineTestRunTip())->row(self::facts(token: 'tok', rounds: [self::round('r1', online: true, secret: 1)]));
        self::assertNotNull($tip);
        self::assertSame('event_wizard.get_ready.online_test_run_note_secret', $tip->noteKey);
        self::assertSame('event_wizard.get_ready.online_test_run_note', (new OnlineTestRunTip())->row(self::facts(token: 'tok', rounds: [self::round('r1', online: true)]))?->noteKey);
    }

    public function testOneTestRunInTheList(): void
    {
        $secret = [self::round('r1', online: true, secret: 1)];
        $stopwatch = new StopwatchTestRunTip();

        // The online test run (join link on, before the start) is the one - the stopwatch tip stays away
        self::assertNotNull((new OnlineTestRunTip())->row(self::facts(token: 'tok', rounds: $secret, toolkit: true)));
        self::assertNull($stopwatch->row(self::facts(token: 'tok', rounds: $secret, toolkit: true)));
        // Without the join link there is no online test run: the stopwatch tip is the one
        self::assertNotNull($stopwatch->row(self::facts(token: null, rounds: $secret, toolkit: true)));
    }

    public function testNoHallThingsForAnOnlineEvent(): void
    {
        $rounds = [self::round('r1', online: true, entries: 3)];

        self::assertNull((new JudgesItem())->row(self::facts(token: null, rounds: $rounds)), 'no judges suggestion');
        // Judges added anyway still show as done
        self::assertTrue((new JudgesItem())->row(self::facts(token: null, rounds: $rounds, referees: 2))?->done);
        self::assertNull((new NameTagsItem())->row(self::facts(token: null, rounds: $rounds, going: 3)));
        self::assertNull((new TimerScreenTip())->row(self::facts(token: null, rounds: $rounds, toolkit: true, screens: 1)));

        // In person they are all there
        self::assertNotNull((new JudgesItem())->row(self::facts(token: null, rounds: $rounds, online: false)));
        self::assertNotNull((new NameTagsItem())->row(self::facts(token: null, rounds: $rounds, going: 3, online: false)));
        self::assertNotNull((new TimerScreenTip())->row(self::facts(token: null, rounds: $rounds, toolkit: true, screens: 1, online: false)));
    }

    public function testStartTimerUntilTheFirstOnlineRoundsStopwatchIsStartedOrScheduled(): void
    {
        $item = new StartTimerTip();

        $row = $item->row(self::facts(token: null, rounds: [self::round('r0', online: false), self::round('r1', online: true)]));
        self::assertNotNull($row);
        self::assertSame('start_timer', $row->key);
        self::assertNull($row->done);
        // To the control room, where the host starts and runs the round
        self::assertSame('online_control_room', $row->route);
        self::assertSame(['roundId' => 'r1'], $row->routeParameters);
        self::assertSame('online_rounds.control.title', $row->linkKey);

        foreach ([RoundStopwatchStatus::SCHEDULED, RoundStopwatchStatus::RUNNING, RoundStopwatchStatus::STOPPED] as $status) {
            self::assertNull($item->row(self::facts(token: null, rounds: [self::round('r1', online: true, stopwatch: $status)])), $status);
        }

        // No round using online timing, or an in-person event: no "Start timer" button to point at
        self::assertNull($item->row(self::facts(token: null, rounds: [self::round('r1', online: false)])));
        self::assertNull($item->row(self::facts(token: null, rounds: [self::round('r1', online: true)], online: false)));
    }

    /**
     * @param list<GetReadyRoundFacts> $rounds
     */
    private static function facts(
        null|string $token,
        array $rounds,
        int $joiners = 0,
        bool $online = true,
        bool $toolkit = false,
        int $referees = 0,
        int $going = 0,
        int $screens = 0,
    ): GetReadyFacts {
        return new GetReadyFacts(
            competitionId: self::EVENT,
            isDraft: false,
            isOnline: $online,
            dateFrom: null,
            dateTo: null,
            registrationManaged: false,
            capacity: null,
            participantsGoing: $going,
            refereesCount: $referees,
            screenDisplaysCount: $screens,
            rounds: $rounds,
            toolkitAvailable: $toolkit,
            now: new DateTimeImmutable(self::NOW),
            onlineJoinToken: $token,
            onlineJoiners: $joiners,
        );
    }

    private static function round(
        string $id,
        bool $online,
        string $startsAt = '2026-11-01 10:00:00',
        int $secret = 0,
        int $entries = 0,
        null|string $stopwatch = null,
    ): GetReadyRoundFacts {
        return new GetReadyRoundFacts(
            roundId: $id,
            name: 'Round ' . $id,
            startsAt: new DateTimeImmutable($startsAt),
            minutesLimit: 60,
            stopwatchStatus: $stopwatch,
            stopwatchStartedAt: null,
            tableNumbersOff: false,
            puzzlesCount: 1,
            secretPuzzlesCount: $secret,
            entriesTotal: $entries,
            entriesWithTableNumber: 0,
            usesOnlineTiming: $online,
        );
    }
}
