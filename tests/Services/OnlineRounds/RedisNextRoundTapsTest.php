<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Redis;
use SpeedPuzzling\Web\Services\OnlineRounds\RedisNextRoundTaps;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * Against a real Redis (`redis-state`), under a key prefix of its own, like RedisOnlinePresenceTest
 */
final class RedisNextRoundTapsTest extends TestCase
{
    public function testATapIsKeptPerPersonAndExpires(): void
    {
        $dsn = $_SERVER['REDIS_STATE_DSN'] ?? $_ENV['REDIS_STATE_DSN'] ?? 'redis://redis-state:6379';
        self::assertIsString($dsn);
        $redis = RedisAdapter::createConnection($dsn, ['timeout' => 2]);
        self::assertInstanceOf(Redis::class, $redis);

        $prefix = 'test_next_round:' . Uuid::uuid7()->toString() . ':';
        $person = '018D0050-0000-0000-0000-000000000201';
        $taps = new RedisNextRoundTaps($redis, new NullLogger(), $prefix);

        try {
            self::assertNull($taps->lastOf($person));

            $taps->record($person, 1_791_979_200_123);
            $taps->record($person, 1_791_979_300_123);

            self::assertSame(1_791_979_300_123, $taps->lastOf(strtolower($person)));
            self::assertNull($taps->lastOf('018d0050-0000-0000-0000-000000000202'));
            self::assertEqualsWithDelta(RedisNextRoundTaps::TTL_SECONDS, $redis->ttl($prefix . strtolower($person)), 60);
        } finally {
            $redis->del($prefix . strtolower($person));
        }
    }
}
