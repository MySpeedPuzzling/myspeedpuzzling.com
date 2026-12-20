<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Stage;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Redis;
use SpeedPuzzling\Web\Services\OnlineRounds\InMemoryOnlinePresence;
use SpeedPuzzling\Web\Services\OnlineRounds\RedisOnlinePresence;
use SpeedPuzzling\Web\Services\Stage\StagePresence;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * Who has the stage page open (venue-parts.md §3 "Rules and edge cases"): a host who keeps beating stays there however
 * long the day is, two hosts beating at once never push each other out, a host who stops is gone after 30 s and one
 * who leaves at once. Against the in-process double and against the real Redis script (`redis-state`, like
 * RedisOnlinePresenceTest), whose every beat renews the day's expiry.
 */
final class StagePresenceTest extends TestCase
{
    private const string EVENT = '018d0050-0000-0000-0000-000000000001';
    private const string DAY = '2026-10-14';
    private const string ANNA = '018D0000-0000-0000-0000-00000000000A';
    private const string BEN = '018d0000-0000-0000-0000-00000000000b';

    public function testAHostWhoKeepsBeatingStaysForHoursAndOneWhoStopsGoes(): void
    {
        $presence = new StagePresence(new InMemoryOnlinePresence(), new NullLogger());
        $nowMs = 1_000_000;

        // Two hours of beats, every 10 s - Ben stops after 15 minutes
        for ($at = 0; $at <= 2 * 3600 * 1000; $at += StagePresence::BEAT_MS) {
            $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, $nowMs + $at);

            if ($at <= 15 * 60 * 1000) {
                $presence->beat(self::EVENT, self::DAY, self::BEN, false, true, $nowMs + $at);
            }

            if ($at === 15 * 60 * 1000) {
                self::assertSame([strtolower(self::ANNA), self::BEN], array_keys($presence->presentOn(self::EVENT, self::DAY, $nowMs + $at)), 'past ten minutes both are there');
            }
        }

        $end = $nowMs + 2 * 3600 * 1000;
        self::assertSame([strtolower(self::ANNA) => ['seenMs' => $end, 'camera' => true, 'screen' => false]], $presence->presentOn(self::EVENT, self::DAY, $end));
        self::assertSame([], $presence->presentOn(self::EVENT, '2026-10-15', $end), 'another day');

        $presence->left(self::EVENT, self::DAY, self::ANNA, $end + 1);
        self::assertSame([], $presence->presentOn(self::EVENT, self::DAY, $end + 2), 'Leave = gone at once');
        $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, $end + 3);
        self::assertCount(1, $presence->presentOn(self::EVENT, self::DAY, $end + 3 + StagePresence::GONE_AFTER_MS));
        self::assertSame([], $presence->presentOn(self::EVENT, self::DAY, $end + 4 + StagePresence::GONE_AFTER_MS));
    }

    /**
     * One host, two pages (a laptop with the camera, a phone without): each page keeps its own field, so their beats
     * never overwrite each other - the host stays "with a camera" while any of their pages has one (no flapping speaker,
     * no signal to every phone at each beat), and leaving one page keeps the other
     */
    public function testOneHostOnTwoDevicesIsOneSteadyPresence(): void
    {
        $presence = new StagePresence(new InMemoryOnlinePresence(), new NullLogger());

        for ($at = 0; $at <= 60_000; $at += StagePresence::BEAT_MS) {
            $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 1_000 + $at, 'laptop-1');
            $presence->beat(self::EVENT, self::DAY, self::ANNA, false, true, 1_500 + $at, 'phone-2');
            self::assertSame([strtolower(self::ANNA) => ['seenMs' => 1_500 + $at, 'camera' => true, 'screen' => true]], $presence->presentOn(self::EVENT, self::DAY, 1_600 + $at));
        }

        $presence->left(self::EVENT, self::DAY, self::ANNA, 70_000, 'laptop-1');
        self::assertSame([strtolower(self::ANNA) => ['seenMs' => 61_500, 'camera' => false, 'screen' => true]], $presence->presentOn(self::EVENT, self::DAY, 70_001), 'the phone is still there');

        // An old page sends no device: its own field, as before
        $presence->beat(self::EVENT, self::DAY, self::BEN, true, false, 70_002);
        self::assertSame([strtolower(self::ANNA), self::BEN], array_keys($presence->presentOn(self::EVENT, self::DAY, 70_003)));
    }

    public function testInRedisEveryBeatRenewsTheDayAndTwoHostsKeepTheirOwnField(): void
    {
        $dsn = $_SERVER['REDIS_STATE_DSN'] ?? $_ENV['REDIS_STATE_DSN'] ?? 'redis://redis-state:6379';
        self::assertIsString($dsn);
        $redis = RedisAdapter::createConnection($dsn, ['timeout' => 2]);
        self::assertInstanceOf(Redis::class, $redis);
        $prefix = 'test_stage_presence:' . Uuid::uuid7()->toString() . ':';
        $key = $prefix . 'stage:' . self::EVENT . ':' . self::DAY;

        try {
            $presence = new StagePresence(new RedisOnlinePresence($redis, $prefix), new NullLogger());
            $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 1_000);
            $presence->beat(self::EVENT, self::DAY, self::BEN, true, false, 1_000);
            self::assertSame([strtolower(self::ANNA), self::BEN], array_keys($presence->presentOn(self::EVENT, self::DAY, 1_000)));

            // The day's hash expires only hours after the last beat - and a beat pushes it out again
            $redis->expire($key, 5);
            $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 11_000);
            self::assertGreaterThan(3600, $redis->ttl($key));
            self::assertCount(2, $presence->presentOn(self::EVENT, self::DAY, 11_000));
        } finally {
            $redis->del($key);
        }
    }
}
