<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\EventWizard;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\GetReadyFacts;
use SpeedPuzzling\Web\Results\GetReadyRoundFacts;
use SpeedPuzzling\Web\Services\EventWizard\GetReady\JoinLinkItem;
use SpeedPuzzling\Web\Services\EventWizard\GetReady\OnlineTestRunTip;

/**
 * The "Get ready" rows of the join link (docs/features/online-competitions/join-link.md §3.6, D2): "Join link - share
 * it" and "Do a test run" - when they exist, when the first is done, where they link. For every organiser (not toolkit).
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

    /**
     * @param list<GetReadyRoundFacts> $rounds
     */
    private static function facts(null|string $token, array $rounds, int $joiners = 0): GetReadyFacts
    {
        return new GetReadyFacts(
            competitionId: self::EVENT,
            isDraft: false,
            isOnline: true,
            dateFrom: null,
            dateTo: null,
            registrationManaged: false,
            capacity: null,
            participantsGoing: 0,
            refereesCount: 0,
            screenDisplaysCount: 0,
            rounds: $rounds,
            toolkitAvailable: false,
            now: new DateTimeImmutable(self::NOW),
            onlineJoinToken: $token,
            onlineJoiners: $joiners,
        );
    }

    private static function round(string $id, bool $online, string $startsAt = '2026-11-01 10:00:00'): GetReadyRoundFacts
    {
        return new GetReadyRoundFacts(
            roundId: $id,
            name: 'Round ' . $id,
            startsAt: new DateTimeImmutable($startsAt),
            minutesLimit: 60,
            stopwatchStatus: null,
            stopwatchStartedAt: null,
            tableNumbersOff: false,
            puzzlesCount: 1,
            secretPuzzlesCount: 0,
            entriesTotal: 0,
            entriesWithTableNumber: 0,
            usesOnlineTiming: $online,
        );
    }
}
