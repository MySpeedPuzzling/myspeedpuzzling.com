<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Query\GetLiveEventCandidates;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Results\LiveEventCandidate;
use SpeedPuzzling\Web\Services\LiveEventShortcuts;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use SpeedPuzzling\Web\Tests\TestDouble\ThrowingCache;
use SpeedPuzzling\Web\Value\LiveEventDays;
use SpeedPuzzling\Web\Value\LiveEventRoundTime;
use SpeedPuzzling\Web\Value\LiveEventWhen;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * "Your event is live" around midnight, whose zone "starts at" is said in, and how often a broken cache is a warning -
 * the service over candidates already in its cache (no statement), at the moments that matter
 */
final class LiveEventShortcutsTest extends TestCase
{
    private const string PLAYER = '019b0000-0000-7000-8000-0000000000aa';
    private const string PRAGUE = 'Europe/Prague';

    /**
     * A round live past midnight keeps the pill (Live) on a day of no round of its own until its window ends - then
     * it is gone, never "Today" (2026-10-13 in Prague, CEST = UTC+2)
     *
     * @return iterable<string, array{string, null|int, string, null|string}>
     */
    public static function roundsLivePastTheDay(): iterable
    {
        // 23:00 without a limit: live until 01:00
        yield '23:00 no limit at 00:05' => ['2026-10-13 23:00', null, '2026-10-14 00:05', '2026-10-14 01:00'];
        yield '23:00 no limit at 01:05' => ['2026-10-13 23:00', null, '2026-10-14 01:05', null];
        // 23:30 with 60 minutes: live until 00:30
        yield '23:30 + 60 min at 00:05' => ['2026-10-13 23:30', 60, '2026-10-14 00:05', '2026-10-14 00:30'];
        yield '23:30 + 60 min at 01:05' => ['2026-10-13 23:30', 60, '2026-10-14 01:05', null];
        // The evening itself: the pill stays past midnight for as long as the round runs
        yield '23:00 no limit at 23:10' => ['2026-10-13 23:00', null, '2026-10-13 23:10', '2026-10-14 01:00'];
    }

    /**
     * @param string $roundAt local time in Prague
     * @param string $at local time in Prague
     * @param null|string $goneAt local time in Prague, null = no pill
     */
    #[DataProvider('roundsLivePastTheDay')]
    public function testARoundLivePastMidnightKeepsItUntilItEnds(string $roundAt, null|int $limit, string $at, null|string $goneAt): void
    {
        $start = self::prague($roundAt);
        $candidate = self::candidate([new LiveEventRoundTime($start, self::PRAGUE, $limit)]);
        $shortcuts = $this->service([$candidate], self::prague($at))->forPlayer(self::PLAYER);

        if ($goneAt === null) {
            self::assertSame([], $shortcuts);

            return;
        }

        self::assertCount(1, $shortcuts);
        self::assertSame(LiveEventWhen::LIVE, $shortcuts[0]->when->state);
        self::assertSame(self::prague($goneAt), $shortcuts[0]->goneAt);
        self::assertSame($start, $shortcuts[0]->windows[0][0]);
    }

    /**
     * "starts at" is said in the zone of the round that starts next - not the event's first round's
     */
    public function testTheTimeIsSaidInTheZoneOfTheRoundThatStarts(): void
    {
        $london = new DateTimeImmutable('2026-10-14 14:00', new \DateTimeZone('Europe/London'))->getTimestamp();
        $prague = self::prague('2026-10-14 18:00');
        $candidate = self::candidate([new LiveEventRoundTime($london, 'Europe/London', 30), new LiveEventRoundTime($prague, self::PRAGUE, 30)]);

        // 14:30 in London: its round is over, Prague's 18:00 is next
        [$shortcut] = $this->service([$candidate], $london + 3600)->forPlayer(self::PLAYER);
        self::assertSame($prague, $shortcut->when->nextStart);
        self::assertSame(self::PRAGUE, $shortcut->zoneOf($prague));
        self::assertSame('Europe/London', $shortcut->zoneOf($london));
        // The day ends at the later midnight of the two zones (London's, 23:00 UTC)
        self::assertSame(new DateTimeImmutable('2026-10-15 00:00', new \DateTimeZone('Europe/London'))->getTimestamp(), $shortcut->goneAt);
    }

    /**
     * A Redis outage would fail every signed-in page view: one warning (= a Sentry issue) a minute per worker, the rest
     * info - and the page always gets its answer
     */
    public function testABrokenCacheWarnsOnceAMinute(): void
    {
        $clock = new MockClock(new DateTimeImmutable('2026-10-14 12:00:00 UTC'));
        $logger = new InMemoryLogger();
        $service = new LiveEventShortcuts(new GetLiveEventCandidates(self::createStub(Connection::class)), $clock, new ThrowingCache(), $logger);

        self::assertSame([], $service->forPlayer(self::PLAYER));
        self::assertSame([], $service->forPlayer(self::PLAYER));
        $clock->sleep(59);
        self::assertSame([], $service->forPlayer(self::PLAYER));
        $clock->sleep(1);
        self::assertSame([], $service->forPlayer(self::PLAYER));

        self::assertSame(['warning', 'info', 'info', 'warning'], array_column($logger->records, 'level'));
        self::assertSame(self::PLAYER, $logger->records[0]['context']['player_id'] ?? null);
        self::assertInstanceOf(\Throwable::class, $logger->records[0]['context']['exception'] ?? null);
    }

    /**
     * @param list<LiveEventCandidate> $candidates
     */
    private function service(array $candidates, int $now): LiveEventShortcuts
    {
        $cache = new ArrayAdapter();
        $cache->get('live-events-v2-' . self::PLAYER, static fn (): array => $candidates);

        return new LiveEventShortcuts(
            new GetLiveEventCandidates(self::createStub(Connection::class)),
            new MockClock(new DateTimeImmutable('@' . $now)),
            $cache,
            new InMemoryLogger(),
        );
    }

    /**
     * @param list<LiveEventRoundTime> $rounds the days come from their starts, as GetLiveEventCandidates reads them
     */
    private static function candidate(array $rounds): LiveEventCandidate
    {
        return new LiveEventCandidate(
            competitionId: '019b0000-0000-7000-8000-0000000000bb',
            reference: new CompetitionReference('Midnight Marathon', 'midnight-marathon'),
            isOnline: false,
            isOrganiser: false,
            competeToken: null,
            joinToken: null,
            venueSlug: null,
            roundIds: [],
            days: LiveEventDays::ofRoundDays(array_map(static fn (LiveEventRoundTime $round): array => [
                'zone' => $round->zone,
                'day' => new DateTimeImmutable('@' . $round->startsAt)->setTimezone(new \DateTimeZone($round->zone))->format('Y-m-d'),
            ], $rounds)),
            roundTimes: $rounds,
        );
    }

    private static function prague(string $local): int
    {
        return new DateTimeImmutable($local, new \DateTimeZone(self::PRAGUE))->getTimestamp();
    }
}
