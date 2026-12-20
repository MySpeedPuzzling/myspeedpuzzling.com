<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Redis;
use SpeedPuzzling\Web\Services\OnlineRounds\NextRoundTaps;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Services\OnlineRounds\RedisNextRoundTaps;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryNextRoundTaps;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * Against a real Redis (`redis-state`), under a key prefix of its own, like RedisOnlinePresenceTest - and the tests' double
 * answers the same
 */
final class RedisNextRoundTapsTest extends TestCase
{
    private const int NOW = 1_791_979_200_123;
    private const string PERSON = '018D0050-0000-0000-0000-000000000201';
    private const string OTHER = '018d0050-0000-0000-0000-000000000202';
    private const string NEXT = '018D0050-0000-0000-0000-000000000902';
    private const string SOLO = '018d0050-0000-0000-0000-000000000901';

    private string $prefix;

    protected function setUp(): void
    {
        $this->prefix = 'test_next_round:' . Uuid::uuid7()->toString() . ':';
        InMemoryNextRoundTaps::reset();
    }

    protected function tearDown(): void
    {
        InMemoryNextRoundTaps::reset();
        $redis = self::redis();
        $redis->del(array_map(fn (string $key): string => $this->prefix . strtolower($key), [self::PERSON, self::OTHER, 'round:' . self::NEXT, 'stays:' . self::NEXT]));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function stores(): iterable
    {
        yield 'redis' => [true];
        yield 'the double' => [false];
    }

    #[DataProvider('stores')]
    public function testATapIsThePersonsTheHostsButtonEverybodys(bool $real): void
    {
        $taps = $this->taps($real);
        self::assertNull($taps->lastOf(self::PERSON, self::NEXT));

        $taps->record(self::PERSON, self::NEXT, self::NOW);
        $taps->record(self::PERSON, self::NEXT, self::NOW + 1000);
        self::assertSame(self::NOW + 1000, $taps->lastOf(strtolower(self::PERSON), strtolower(self::NEXT)));
        self::assertNull($taps->lastOf(self::OTHER, self::NEXT));
        self::assertNull($taps->calledAt(self::NEXT), 'one person\'s tap calls nobody');

        $taps->recordForEverybody(self::NEXT, self::NOW + 2000, onlyIfKnown: true);
        self::assertNull($taps->lastOf(self::OTHER, self::NEXT), 'nothing to renew');
        $taps->recordForEverybody(self::NEXT, self::NOW + 2000);
        // A moment before: a start moved later never takes a host's word back
        $taps->recordForEverybody(self::NEXT, self::NOW);
        self::assertSame(self::NOW + 2000, $taps->lastOf(self::OTHER, self::NEXT));
        self::assertSame(self::NOW + 2000, $taps->lastOf(self::PERSON, self::NEXT), 'the later of the two');
        self::assertNull($taps->lastOf(self::OTHER, self::SOLO), 'of that round only');
        $taps->recordForEverybody(strtolower(self::NEXT), self::NOW + 3000, onlyIfKnown: true);
        self::assertSame(self::NOW + 3000, $taps->lastOf(self::OTHER, self::NEXT));
        self::assertSame(self::NOW + 3000, $taps->calledAt(self::NEXT));
    }

    #[DataProvider('stores')]
    public function testWhoStaysIsWhosePageBeatLatelyAndWasNotCalledSince(bool $real): void
    {
        $taps = $this->taps($real);
        self::assertSame([], $taps->staying(self::NEXT, self::NOW));

        $taps->stays(self::PERSON, self::NEXT, self::SOLO, self::NOW);
        $taps->stays(self::OTHER, self::NEXT, self::SOLO, self::NOW + 1000);
        $seen = static fn (int $atMs): array => ['roundId' => self::SOLO, 'seenMs' => $atMs];
        $staying = $taps->staying(strtolower(self::NEXT), self::NOW + 1000);
        ksort($staying);
        self::assertSame([strtolower(self::PERSON) => $seen(self::NOW), self::OTHER => $seen(self::NOW + 1000)], $staying);

        // A page that was closed
        self::assertSame([self::OTHER], array_keys($taps->staying(self::NEXT, self::NOW + OnlinePresence::GONE_AFTER_MS)));

        // Who tapped is gone at once, so is everybody once the hosts called - until a page says again that it stays
        $taps->record(self::OTHER, self::NEXT, self::NOW + 1500);
        self::assertSame([strtolower(self::PERSON)], array_keys($taps->staying(self::NEXT, self::NOW + 1500)));
        $taps->recordForEverybody(self::NEXT, self::NOW + 2000);
        self::assertSame([], $taps->staying(self::NEXT, self::NOW + 2000));
        $taps->stays(self::PERSON, self::NEXT, self::SOLO, self::NOW + 2001);
        self::assertCount(1, $taps->staying(self::NEXT, self::NOW + 2001));
    }

    public function testEverythingExpires(): void
    {
        $taps = $this->taps(true);
        $taps->record(self::PERSON, self::NEXT, self::NOW);
        $taps->recordForEverybody(self::NEXT, self::NOW);
        $taps->stays(self::PERSON, self::NEXT, self::SOLO, self::NOW);

        foreach ([self::PERSON => RedisNextRoundTaps::TTL_SECONDS, 'round:' . self::NEXT => RedisNextRoundTaps::TTL_SECONDS, 'stays:' . self::NEXT => RedisNextRoundTaps::STAYS_TTL_SECONDS] as $key => $seconds) {
            self::assertEqualsWithDelta($seconds, self::redis()->ttl($this->prefix . strtolower($key)), 60, $key);
        }
    }

    /**
     * Read by every page that stays, every few seconds: with redis-state gone each would be an issue of its own (Sentry's
     * hourly cap) - no answer is "stays", and a tap throws so that the page says so
     */
    public function testWithoutRedisAReadSaysNothingLouderThanInfoAndAWriteThrows(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info');
        $logger->expects(self::never())->method('warning');
        $taps = new RedisNextRoundTaps(new Redis(), $logger, $this->prefix);

        self::assertNull($taps->lastOf(self::PERSON, self::NEXT));
        $this->expectException(\Throwable::class);
        $taps->record(self::PERSON, self::NEXT, self::NOW);
    }

    private function taps(bool $real): NextRoundTaps
    {
        return $real ? new RedisNextRoundTaps(self::redis(), new NullLogger(), $this->prefix) : new InMemoryNextRoundTaps();
    }

    private static function redis(): Redis
    {
        $dsn = $_SERVER['REDIS_STATE_DSN'] ?? $_ENV['REDIS_STATE_DSN'] ?? 'redis://redis-state:6379';
        self::assertIsString($dsn);
        $redis = RedisAdapter::createConnection($dsn, ['timeout' => 2]);
        self::assertInstanceOf(Redis::class, $redis);

        return $redis;
    }
}
