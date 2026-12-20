<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Redis;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Services\OnlineRounds\RedisOnlinePresence;
use SpeedPuzzling\Web\Value\OnlineVideoConnection;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * The heartbeat's Lua script against a real Redis (`redis-state` in compose and in CI), like RedisApiUsageCounterTest.
 * Every test writes under its own key prefix, so parallel ParaTest workers never meet.
 */
final class RedisOnlinePresenceTest extends TestCase
{
    private const string ROUND = '018D0050-0000-0000-0000-000000000101';
    private const string PARTICIPANT = '018D0050-0000-0000-0000-000000000201';
    private const string OTHER_PARTICIPANT = '018d0050-0000-0000-0000-000000000202';

    private Redis $redis;
    private string $prefix;
    private RedisOnlinePresence $presence;

    protected function setUp(): void
    {
        $dsn = $_SERVER['REDIS_STATE_DSN'] ?? $_ENV['REDIS_STATE_DSN'] ?? 'redis://redis-state:6379';
        self::assertIsString($dsn);

        $redis = RedisAdapter::createConnection($dsn, ['timeout' => 2]);
        self::assertInstanceOf(Redis::class, $redis);

        $this->redis = $redis;
        $this->prefix = 'test_online_presence:' . Uuid::uuid7()->toString() . ':';
        $this->presence = new RedisOnlinePresence($this->redis, $this->prefix);
    }

    protected function tearDown(): void
    {
        $iterator = null;

        do {
            /** @var false|list<string> $keys */
            $keys = $this->redis->scan($iterator, $this->prefix . '*', 1000);

            if (is_array($keys) && $keys !== []) {
                $this->redis->del($keys);
            }
        } while ($iterator > 0);
    }

    public function testTheLastBeatOfEveryParticipantPerRound(): void
    {
        $this->presence->beat(self::ROUND, self::PARTICIPANT, ['deviceId' => 'a', 'visible' => true, 'clock' => ['offsetMs' => -12.0, 'rttMs' => 38.0]], 1_000);
        $this->presence->beat(strtolower(self::ROUND), strtolower(self::PARTICIPANT), ['deviceId' => 'b', 'visible' => false], 16_000);
        $this->presence->beat(self::ROUND, self::OTHER_PARTICIPANT, ['deviceId' => 'c', 'camera' => null], 5_000);
        $this->presence->beat('018d0050-0000-0000-0000-000000000199', self::PARTICIPANT, ['deviceId' => 'd'], 7_000);

        $presence = $this->presence->forRound(self::ROUND);
        // A hash has no order
        ksort($presence);

        self::assertSame([
            strtolower(self::PARTICIPANT) => ['deviceId' => 'b', 'visible' => false, 'lastSeenMs' => 16_000],
            self::OTHER_PARTICIPANT => ['deviceId' => 'c', 'camera' => null, 'lastSeenMs' => 5_000],
        ], $presence);
    }

    public function testFloatsComeBackAsFloats(): void
    {
        $this->presence->beat(self::ROUND, self::PARTICIPANT, ['clock' => ['offsetMs' => -12.0, 'rttMs' => 38.5]], 1_000);

        self::assertSame(
            [strtolower(self::PARTICIPANT) => ['clock' => ['offsetMs' => -12.0, 'rttMs' => 38.5], 'lastSeenMs' => 1_000]],
            $this->presence->forRound(self::ROUND),
        );
    }

    /**
     * Another device on the same link beats into a field of its own (`{participantId}#other`) - never over the holder's
     */
    public function testAnotherDevicesBeatIsKeptApart(): void
    {
        $this->presence->beat(self::ROUND, self::PARTICIPANT, ['deviceId' => 'phone', 'visible' => true], 1_000);
        $this->presence->beat(self::ROUND, self::PARTICIPANT, ['deviceId' => 'laptop', 'visible' => false], 2_000, holdsEntry: false);
        $this->presence->beat(self::ROUND, self::OTHER_PARTICIPANT, ['deviceId' => 'tablet'], 3_000, holdsEntry: false);

        $presence = $this->presence->forRound(self::ROUND);
        ksort($presence);

        self::assertSame([
            strtolower(self::PARTICIPANT) => ['deviceId' => 'phone', 'visible' => true, 'lastSeenMs' => 1_000, 'otherDevice' => ['deviceId' => 'laptop', 'lastSeenMs' => 2_000]],
            self::OTHER_PARTICIPANT => ['otherDevice' => ['deviceId' => 'tablet', 'lastSeenMs' => 3_000]],
        ], $presence);
        self::assertSame(1, $this->redis->hExists($this->prefix . strtolower(self::ROUND), strtolower(self::PARTICIPANT) . RedisOnlinePresence::OTHER_DEVICE_SUFFIX) ? 1 : 0);
    }

    /**
     * Whichever device holds the entry: a paired page learns when its partner was heard last. Bounded - a link opened on
     * ever more devices keeps the last few only.
     */
    public function testEveryDevicesLastBeatIsKnownAndTheRoundsPresenceDoesNotShowIt(): void
    {
        $this->presence->beat(self::ROUND, self::PARTICIPANT, ['deviceId' => 'phone'], 1_765_000_001_000);
        $this->presence->beat(self::ROUND, self::PARTICIPANT, ['deviceId' => 'laptop'], 1_765_000_002_000, holdsEntry: false);
        $this->presence->beat(self::ROUND, self::OTHER_PARTICIPANT, ['deviceId' => 'tablet'], 1_765_000_003_000);

        $lastSeen = $this->presence->lastSeenOfDevices(self::ROUND, self::PARTICIPANT);
        ksort($lastSeen);
        self::assertSame(['laptop' => 1_765_000_002_000, 'phone' => 1_765_000_001_000], $lastSeen);
        self::assertCount(2, $this->presence->forRound(self::ROUND));
        self::assertSame([], $this->presence->lastSeenOfDevices(self::ROUND, '018d0050-0000-0000-0000-000000000999'));

        foreach (range(1, 4) as $i) {
            $this->presence->beat(self::ROUND, self::PARTICIPANT, ['deviceId' => "new-{$i}"], 1_765_000_010_000 + $i, holdsEntry: false);
        }

        $lastSeen = array_keys($this->presence->lastSeenOfDevices(self::ROUND, self::PARTICIPANT));
        sort($lastSeen);
        self::assertSame(['new-1', 'new-2', 'new-3', 'new-4'], $lastSeen);
    }

    public function testARoundNobodyBeatInIsEmpty(): void
    {
        self::assertSame([], $this->presence->forRound(self::ROUND));
    }

    /**
     * redis-state never evicts (64 MB, noeviction): every beat renews the round's expiry
     */
    public function testEveryBeatRenewsTheRoundsExpiry(): void
    {
        $this->presence->beat(self::ROUND, self::PARTICIPANT, ['deviceId' => 'a'], 1_000);
        $this->redis->expire($this->prefix . strtolower(self::ROUND), 10);

        $this->presence->beat(self::ROUND, self::OTHER_PARTICIPANT, ['deviceId' => 'b'], 2_000);

        $ttl = $this->redis->ttl($this->prefix . strtolower(self::ROUND));
        self::assertIsInt($ttl);
        self::assertGreaterThan(RedisOnlinePresence::TTL_SECONDS - 60, $ttl);
        self::assertLessThanOrEqual(RedisOnlinePresence::TTL_SECONDS, $ttl);
    }

    public function testBeatsAgainAfterRedisForgotTheScript(): void
    {
        $this->presence->beat(self::ROUND, self::PARTICIPANT, ['deviceId' => 'a'], 1_000);
        // What a Redis restart does to the script cache
        $this->redis->script('flush');
        $this->presence->beat(self::ROUND, self::PARTICIPANT, ['deviceId' => 'b'], 2_000);

        self::assertSame([strtolower(self::PARTICIPANT) => ['deviceId' => 'b', 'lastSeenMs' => 2_000]], $this->presence->forRound(self::ROUND));
    }

    public function testAValueThatIsNoBeatIsLeftOut(): void
    {
        $this->presence->beat(self::ROUND, self::PARTICIPANT, ['deviceId' => 'a'], 1_000);
        $this->redis->hSet($this->prefix . strtolower(self::ROUND), self::OTHER_PARTICIPANT, 'not json');

        self::assertSame([strtolower(self::PARTICIPANT) => ['deviceId' => 'a', 'lastSeenMs' => 1_000]], $this->presence->forRound(self::ROUND));
    }

    /**
     * The last time none of a person's devices was there - a device that came back no longer knows it (StudioGuestPresence)
     */
    public function testThePersonsLastSilenceIsKept(): void
    {
        $presence = $this->presence;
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
        $presence = $this->presence;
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
        $ttl = $this->redis->ttl($this->prefix . 'people:event-1');
        self::assertIsInt($ttl);
        self::assertGreaterThan(0, $ttl, 'redis-state never evicts: nothing without an expiry');
    }

    /**
     * Each device speaks for itself only, whenever its report comes; of one device the camera that went out last counts
     */
    public function testEachDeviceKeepsTheConnectionItReported(): void
    {
        $presence = $this->presence;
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
