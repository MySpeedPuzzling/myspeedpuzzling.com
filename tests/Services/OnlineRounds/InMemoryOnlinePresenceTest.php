<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Services\OnlineRounds\InMemoryOnlinePresence;
use SpeedPuzzling\Web\Value\OnlineVideoConnection;

final class InMemoryOnlinePresenceTest extends TestCase
{
    private const string ROUND = '018D0050-0000-0000-0000-000000000101';
    private const string OTHER_ROUND = '018d0050-0000-0000-0000-000000000199';
    private const string PARTICIPANT = '018D0050-0000-0000-0000-000000000201';

    public function testTheLastBeatOfEveryParticipantPerRound(): void
    {
        $presence = new InMemoryOnlinePresence();

        $presence->beat(self::ROUND, self::PARTICIPANT, ['deviceId' => 'a', 'visible' => true], 1_000);
        $presence->beat(strtolower(self::ROUND), strtolower(self::PARTICIPANT), ['deviceId' => 'b', 'visible' => false], 16_000);
        $presence->beat(self::ROUND, '018d0050-0000-0000-0000-000000000202', ['deviceId' => 'c'], 5_000);

        self::assertSame([
            strtolower(self::PARTICIPANT) => ['deviceId' => 'b', 'visible' => false, 'lastSeenMs' => 16_000],
            '018d0050-0000-0000-0000-000000000202' => ['deviceId' => 'c', 'lastSeenMs' => 5_000],
        ], $presence->forRound(self::ROUND));
        self::assertSame([], $presence->forRound(self::OTHER_ROUND));
    }

    public function testAnotherDevicesBeatIsKeptApart(): void
    {
        $presence = new InMemoryOnlinePresence();
        $only = '018d0050-0000-0000-0000-000000000202';

        $presence->beat(self::ROUND, self::PARTICIPANT, ['deviceId' => 'phone', 'visible' => true], 1_000);
        $presence->beat(self::ROUND, self::PARTICIPANT, ['deviceId' => 'laptop', 'visible' => false], 2_000, holdsEntry: false);
        $presence->beat(self::ROUND, $only, ['deviceId' => 'tablet'], 3_000, holdsEntry: false);

        self::assertSame([
            strtolower(self::PARTICIPANT) => ['deviceId' => 'phone', 'visible' => true, 'lastSeenMs' => 1_000, 'otherDevice' => ['deviceId' => 'laptop', 'lastSeenMs' => 2_000]],
            $only => ['otherDevice' => ['deviceId' => 'tablet', 'lastSeenMs' => 3_000]],
        ], $presence->forRound(self::ROUND));

        // The laptop takes the link: its beats are the presence now, the phone's older one as "other" is no other device
        $presence->beat(self::ROUND, self::PARTICIPANT, ['deviceId' => 'laptop', 'visible' => true], 4_000);
        self::assertSame(['deviceId' => 'laptop', 'visible' => true, 'lastSeenMs' => 4_000], $presence->forRound(self::ROUND)[strtolower(self::PARTICIPANT)]);
    }

    /**
     * The last time none of a person's devices was there - a device that came back no longer knows it (StudioGuestPresence)
     */
    public function testThePersonsLastSilenceIsKept(): void
    {
        $presence = new InMemoryOnlinePresence();
        $at = 1_792_000_000_000;
        $seen = static fn (): mixed => $presence->lastSeenOfPeople('Event-1', ['Person-A', 'nobody'])['person-a'] ?? null;

        self::assertSame([], $presence->lastSeenOfPeople('event-1', ['person-a']));
        self::assertSame([], $presence->lastSeenOfPeople('event-1', []));

        $presence->seen('event-1', 'person-a', 'phone', $at);
        self::assertSame(['lastMs' => $at, 'gap' => null], $seen());
        // As long as a page may be silent; then the phone is away for longer, but a tablet is there
        $presence->seen('event-1', 'person-a', 'phone', $at + OnlinePresence::GONE_AFTER_MS);
        $presence->seen('event-1', 'person-a', 'tablet', $at + 100_000);
        $presence->seen('event-1', 'person-a', 'tablet', $at + 160_000);
        $presence->seen('event-1', 'person-a', 'phone', $at + 170_000);
        self::assertSame(['lastMs' => $at + 170_000, 'gap' => null], $seen());

        $back = $at + 170_000 + OnlinePresence::GONE_AFTER_MS + 1;
        $presence->seen('event-1', 'person-b', 'phone', $back);
        self::assertSame(['lastMs' => $at + 170_000, 'gap' => null], $seen(), 'somebody else is nothing to them');
        $presence->seen('EVENT-1', 'PERSON-A', 'laptop', $back);
        $presence->seen('event-1', 'person-a', 'phone', $back + 15_000);
        self::assertSame(['lastMs' => $back + 15_000, 'gap' => [$at + 170_000, $back]], $seen(), 'known also while they stay');
        self::assertCount(3, $presence->devicesOfPeople('event-1', ['person-a'])['person-a'] ?? []);
        self::assertSame(['person-a', 'person-b'], array_keys($presence->devicesOfPeople('event-1', ['person-a', 'person-b'])));
    }

    public function testAPersonIsSeenInTheEventWhicheverRoundTheirPageShows(): void
    {
        $presence = new InMemoryOnlinePresence();
        $from = 1_792_000_000_000;
        $presence->seen('EVENT-1', 'PERSON-A', 'Phone', $from);
        $presence->seen('event-1', 'person-a', 'Phone', $from + 45_000);
        $presence->seen('event-1', 'person-a', 'laptop', $from + 46_000);
        $presence->seen('event-1', 'person-b', '7', $from + 5_000);
        $presence->seen('event-2', 'person-c', 'phone', $from + 7_000);

        self::assertEquals([
            'person-a' => [
                'Phone' => ['sinceMs' => $from, 'lastMs' => $from + 45_000, 'connection' => null],
                'laptop' => ['sinceMs' => $from + 46_000, 'lastMs' => $from + 46_000, 'connection' => null],
            ],
            'person-b' => ['7' => ['sinceMs' => $from + 5_000, 'lastMs' => $from + 5_000, 'connection' => null]],
        ], $presence->devicesOfPeople('Event-1', ['Person-A', 'person-b', 'person-c']));
        self::assertSame([], $presence->devicesOfPeople('event-1', []));
        self::assertSame([], $presence->devicesOfPeople('event-3', ['person-a']));

        // Gone for longer than a page may be silent: back, but not there since
        $back = $from + 45_000 + OnlinePresence::GONE_AFTER_MS + 1;
        $presence->seen('event-1', 'person-a', 'Phone', $back);
        self::assertSame(
            ['sinceMs' => $back, 'lastMs' => $back, 'connection' => null],
            $presence->devicesOfPeople('event-1', ['person-a'])['person-a']['Phone'] ?? null,
        );

        // The last few devices only, whatever sends
        foreach (['c', 'd', 'e', 'f'] as $index => $device) {
            $presence->seen('event-1', 'person-a', $device, $from + 200_000 + $index);
        }

        self::assertEqualsCanonicalizing(['c', 'd', 'e', 'f'], array_keys($presence->devicesOfPeople('event-1', ['person-a'])['person-a'] ?? []));
        self::assertSame([], $presence->forRound('event-1'), 'no beat of a round');
    }

    /**
     * Each device speaks for itself only, whenever its report comes; of one device the camera that went out last counts
     */
    public function testEachDeviceKeepsTheConnectionItReported(): void
    {
        $presence = new InMemoryOnlinePresence();
        $at = 1_792_000_000_000;
        $said = static function (string $id, int $sinceMs): OnlineVideoConnection {
            $connection = OnlineVideoConnection::read(['id' => $id, 'sinceMs' => $sinceMs]);
            self::assertNotNull($connection);

            return $connection;
        };

        $presence->seen('event-1', 'person-a', 'phone', $at);
        self::assertNull(self::connectionOf($presence, 'phone'), 'nothing reported');
        $presence->seen('EVENT-1', 'PERSON-A', 'phone', $at + 1_000, $said('phone-1', 500));
        $presence->seen('event-1', 'person-a', 'laptop', $at + 2_000, $said('laptop-1', 900));
        self::assertSame(['phone-1', 'laptop-1'], [self::connectionOf($presence, 'phone'), self::connectionOf($presence, 'laptop')]);

        // A beat without one (the hall is joined again, a key is fetched) forgets nothing
        $presence->seen('event-1', 'person-a', 'phone', $at + 3_000);
        self::assertSame('phone-1', self::connectionOf($presence, 'phone'));

        // Reconnected; its report of the connection before comes late - and a second tab of it, on for longer, beats on
        $presence->seen('event-1', 'person-a', 'phone', $at + 4_000, $said('phone-2', 3_500));
        $presence->seen('event-1', 'person-a', 'phone', $at + 4_100, $said('phone-1', 500));
        self::assertSame(['phone-2', 'laptop-1'], [self::connectionOf($presence, 'phone'), self::connectionOf($presence, 'laptop')]);

        // The newer one is not reported any more: its tab is closed, the other one is what the device has
        $gone = $at + 4_000 + OnlinePresence::GONE_AFTER_MS;
        $presence->seen('event-1', 'person-a', 'phone', $gone, $said('phone-1', 500));
        self::assertSame('phone-2', self::connectionOf($presence, 'phone'));
        $presence->seen('event-1', 'person-a', 'phone', $gone + 1, $said('phone-1', 500));
        self::assertSame('phone-1', self::connectionOf($presence, 'phone'));

        // A page whose clock runs an hour ahead: the next connection of the device is not kept out by it
        $presence->seen('event-1', 'person-a', 'phone', $gone + 2, $said('phone-3', $gone + 3_600_000));
        $presence->seen('event-1', 'person-a', 'phone', $gone + 5_000, $said('phone-4', $gone + 4_000));
        self::assertSame('phone-4', self::connectionOf($presence, 'phone'));
    }

    /**
     * @phpstan-impure
     */
    private static function connectionOf(OnlinePresence $presence, string $device): null|string
    {
        return $presence->devicesOfPeople('event-1', ['person-a'])['person-a'][$device]['connection'] ?? null;
    }
}
