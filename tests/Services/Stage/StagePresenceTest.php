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
        self::assertSame([strtolower(self::ANNA) => ['seenMs' => $end, 'camera' => true, 'microphone' => false, 'muted' => null, 'screen' => false, 'away' => false, 'goneAtMs' => $end + StagePresence::GONE_AFTER_MS]], $presence->presentOn(self::EVENT, self::DAY, $end));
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
            $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 1_000 + $at, device: 'laptop-1');
            $presence->beat(self::EVENT, self::DAY, self::ANNA, false, true, 1_500 + $at, device: 'phone-2');
            self::assertSame([strtolower(self::ANNA) => ['seenMs' => 1_500 + $at, 'camera' => true, 'microphone' => false, 'muted' => null, 'screen' => true, 'away' => false, 'goneAtMs' => 1_500 + $at + StagePresence::GONE_AFTER_MS]], $presence->presentOn(self::EVENT, self::DAY, 1_600 + $at));
        }

        $presence->left(self::EVENT, self::DAY, self::ANNA, 70_000, device: 'laptop-1');
        self::assertSame([strtolower(self::ANNA) => ['seenMs' => 61_500, 'camera' => false, 'microphone' => false, 'muted' => null, 'screen' => true, 'away' => false, 'goneAtMs' => 61_500 + StagePresence::GONE_AFTER_MS]], $presence->presentOn(self::EVENT, self::DAY, 70_001), 'the phone is still there');

        // An old page sends no device: its own field, as before
        $presence->beat(self::EVENT, self::DAY, self::BEN, true, false, 70_002);
        self::assertSame([strtolower(self::ANNA), self::BEN], array_keys($presence->presentOn(self::EVENT, self::DAY, 70_003)));
    }

    /**
     * A reload of a host on air ("As built: the host stays on air"): the page says `away` as it goes, the host keeps
     * their camera and microphone for AWAY_GRACE_MS, the first beat of the page back ends the grace - and only an asked
     * "Leave" is gone at once
     */
    public function testAHostWhosePageGoesAwayKeepsTheirPlaceForTheGraceOnly(): void
    {
        $presence = new StagePresence(new InMemoryOnlinePresence(), new NullLogger());
        $anna = strtolower(self::ANNA);
        $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 1_000, microphone: true);
        $presence->away(self::EVENT, self::DAY, self::ANNA, true, false, 5_000, microphone: true);

        $held = $presence->presentOn(self::EVENT, self::DAY, 5_000 + StagePresence::AWAY_GRACE_MS);
        self::assertSame(['seenMs' => 5_000, 'camera' => true, 'microphone' => true, 'muted' => null, 'screen' => false, 'away' => true, 'goneAtMs' => 5_000 + StagePresence::AWAY_GRACE_MS], $held[$anna] ?? null, 'kept as they were, the whole grace');
        self::assertSame([], $presence->presentOn(self::EVENT, self::DAY, 5_001 + StagePresence::AWAY_GRACE_MS), 'gone once the grace is over');

        // Back in time: the page's beat is an ordinary beat again
        $presence->away(self::EVENT, self::DAY, self::ANNA, true, false, 100_000, microphone: true);
        $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 108_000, microphone: true);
        self::assertFalse($presence->presentOn(self::EVENT, self::DAY, 108_000)[$anna]['away'] ?? null);
        self::assertCount(1, $presence->presentOn(self::EVENT, self::DAY, 108_000 + StagePresence::GONE_AFTER_MS));

        // A microphone alone keeps a host on the stage (camera off: their initials on the phones)
        $presence->beat(self::EVENT, self::DAY, self::BEN, false, false, 200_000, microphone: true);
        self::assertTrue($presence->presentOn(self::EVENT, self::DAY, 200_000)[self::BEN]['microphone'] ?? null);

        $presence->left(self::EVENT, self::DAY, self::ANNA, 200_001);
        self::assertArrayNotHasKey($anna, $presence->presentOn(self::EVENT, self::DAY, 200_002), 'Leave = gone at once');
    }

    /**
     * Two pages of one host (a duplicated tab, the old tab of a reload): only the page that beat last may go. A stale
     * keepalive `away` - the old page's, arriving after the reloaded page's first beat - changes nothing; the same
     * page's own `away` after its beat is the ordinary order
     */
    public function testOnlyThePageThatBeatLastMayGoAwayOrLeave(): void
    {
        $presence = new StagePresence(new InMemoryOnlinePresence(), new NullLogger());
        $anna = strtolower(self::ANNA);
        $old = 'tab-old-00000001';
        $new = 'tab-new-00000002';

        // The reloaded page beats first, the old page's keepalive comes after it: ignored
        $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 1_000, microphone: true, tab: $old);
        $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 2_000, microphone: true, tab: $new);
        self::assertFalse($presence->away(self::EVENT, self::DAY, self::ANNA, false, false, 2_050, tab: $old));
        $shown = $presence->presentOn(self::EVENT, self::DAY, 2_050)[$anna] ?? null;
        self::assertSame([2_000, false, true, true], [$shown['seenMs'] ?? null, $shown['away'] ?? null, $shown['camera'] ?? null, $shown['microphone'] ?? null], 'the stale away of the old page changed nothing');

        // A duplicated tab closing ("left") never takes the tab that beats now off the stage
        self::assertFalse($presence->left(self::EVENT, self::DAY, self::ANNA, 3_000, tab: $old));
        self::assertArrayHasKey($anna, $presence->presentOn(self::EVENT, self::DAY, 3_000));

        // The page that beat last: its away and its Leave count
        self::assertTrue($presence->away(self::EVENT, self::DAY, self::ANNA, true, false, 4_000, microphone: true, tab: $new));
        self::assertTrue($presence->presentOn(self::EVENT, self::DAY, 4_000)[$anna]['away'] ?? null);
        self::assertTrue($presence->left(self::EVENT, self::DAY, self::ANNA, 5_000, tab: $new));
        self::assertSame([], $presence->presentOn(self::EVENT, self::DAY, 5_000));

        // A page of the release before says no tab: it counts as it always did, and so does any page after it
        $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 6_000);
        self::assertTrue($presence->left(self::EVENT, self::DAY, self::ANNA, 6_500, tab: $old));
        $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 7_000, tab: $new);
        self::assertTrue($presence->away(self::EVENT, self::DAY, self::ANNA, true, false, 7_500));

        // A beat without a tab after a tabbed one (only a page of the release before sends one: every act of this page
        // carries its tab) forgets the stored tab - any page's Leave counts again
        $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 8_000, tab: $new);
        $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 8_500);
        self::assertTrue($presence->left(self::EVENT, self::DAY, self::ANNA, 9_000, tab: $old));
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

            // An away page keeps what it said through the real script too
            $presence->away(self::EVENT, self::DAY, self::BEN, false, false, 12_000, microphone: true);
            $ben = $presence->presentOn(self::EVENT, self::DAY, 12_000)[self::BEN] ?? null;
            self::assertSame([true, true, false], [$ben['away'] ?? null, $ben['microphone'] ?? null, $ben['camera'] ?? null]);

            // The page's tab is kept through the real script: another tab's Leave changes nothing
            $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 13_000, tab: 'tab-live-0000001');
            self::assertFalse($presence->left(self::EVENT, self::DAY, self::ANNA, 13_500, tab: 'tab-gone-0000002'));
            self::assertArrayHasKey(strtolower(self::ANNA), $presence->presentOn(self::EVENT, self::DAY, 13_500));
        } finally {
            $redis->del($key);
        }
    }

    /**
     * "Live, but muted" on the hosts' own pages: what each page says of its microphone, over all pages of the host - one open
     * microphone is enough to be heard; a page without a microphone says nothing, a page of the release before neither
     */
    public function testTheHostsOwnMuteIsKnownOverAllTheirPages(): void
    {
        $presence = new StagePresence(new InMemoryOnlinePresence(), new NullLogger());
        $muted = static fn (): null|bool => $presence->presentOn(self::EVENT, self::DAY, 2_000)[strtolower(self::ANNA)]['muted'] ?? null;

        $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 1_000, microphone: true, device: 'laptop', muted: true);
        self::assertTrue($muted());
        $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 1_100, microphone: false, device: 'phone', muted: false);
        self::assertTrue($muted(), 'the phone has no microphone: it does not count');
        $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 1_200, microphone: true, device: 'phone', muted: false);
        self::assertFalse($muted(), 'heard through the phone');
        $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 1_300, microphone: true, device: 'phone');
        self::assertNull($muted(), 'an open page of before beside it: nothing is claimed');
        $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 1_400, microphone: true, device: 'laptop', muted: false);
        self::assertFalse($muted());

        $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 1_500, microphone: true, device: 'laptop', muted: true);
        $presence->away(self::EVENT, self::DAY, self::ANNA, true, false, 1_600, microphone: true, device: 'phone');
        self::assertTrue($muted(), 'the phone\'s page is closed: nobody hears them through it any more');
        $presence->beat(self::EVENT, self::DAY, self::ANNA, true, false, 1_700, microphone: true, device: 'phone', muted: true);
        $presence->away(self::EVENT, self::DAY, self::ANNA, true, false, 1_800, microphone: true, device: 'laptop');
        self::assertTrue($muted(), 'whichever of them it is');
    }
}
