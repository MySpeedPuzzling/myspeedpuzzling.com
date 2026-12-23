<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Results\LeagueManage;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueNight;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueNightsNow;
use SpeedPuzzling\Web\Results\RoundPuzzlesNow;
use SpeedPuzzling\Web\Value\League\LeagueNightState;

/**
 * The ONE solid button of the page: today's night, else the oldest that waits. Days as offsets from today.
 */
final class LeagueNightsNowTest extends TestCase
{
    /**
     * @param array<string, array{int, null|LeagueNightState}> $nights
     */
    #[DataProvider('seasons')]
    public function testWhatComesFirst(array $nights, null|string $main, null|string $next, int $waitingForTimes, int $waitingToPublish): void
    {
        $now = LeagueNightsNow::of(array_map(self::night(...), array_keys($nights), $nights));

        self::assertSame($main, $now->main?->roundId);
        self::assertSame($next, $now->next?->roundId);
        self::assertCount($waitingForTimes, $now->waitingForTimes);
        self::assertCount($waitingToPublish, $now->waitingToPublish);
    }

    /**
     * @return iterable<string, array{array<string, array{int, null|LeagueNightState}>, null|string, null|string, int, int}>
     */
    public static function seasons(): iterable
    {
        yield 'the oldest that waits, whatever it waits for' => [[
            'published' => [-14, LeagueNightState::Published],
            'in, not published' => [-7, LeagueNightState::Entered],
            'times missing' => [-6, LeagueNightState::Partly],
            'one to come' => [1, LeagueNightState::Upcoming],
        ], 'in, not published', 'one to come', 1, 1];
        yield 'today goes before an older one, also before it starts' => [[
            'old' => [-7, LeagueNightState::ToEnter],
            'playing' => [0, LeagueNightState::Upcoming],
        ], 'playing', 'playing', 1, 0];
        yield 'today done: the older one' => [[
            'old' => [-7, LeagueNightState::ToEnter],
            'playing' => [0, LeagueNightState::Published],
            'later' => [7, LeagueNightState::Upcoming],
        ], 'old', 'later', 1, 0];
        yield 'of two today the one that still needs times' => [[
            'early' => [0, LeagueNightState::Entered],
            'late' => [0, LeagueNightState::Upcoming],
        ], 'late', 'early', 0, 1];
        yield 'published with a time missing today: the missing time, before an older night' => [[
            'old' => [-7, LeagueNightState::ToEnter],
            'playing' => [0, LeagueNightState::Incomplete],
        ], 'playing', null, 1, 0];
        yield 'an older one published with a time missing waits behind what nobody sees yet' => [[
            'incomplete' => [-7, LeagueNightState::Incomplete],
            'old' => [-6, LeagueNightState::ToEnter],
        ], 'old', null, 2, 0];
        yield 'nothing waits' => [['later' => [7, LeagueNightState::Upcoming]], null, 'later', 0, 0];
        yield 'a night of somebody else is never the one' => [['theirs' => [0, null]], null, 'theirs', 0, 0];
    }

    /**
     * @param array{int, null|LeagueNightState} $night
     */
    private static function night(string $roundId, array $night): LeagueNight
    {
        [$offset, $state] = $night;
        $day = new DateTimeImmutable('2026-10-05 UTC')->modify(sprintf('%+d days', $offset));

        return new LeagueNight(
            roundId: $roundId,
            competitionId: 'event',
            competitionName: 'Event',
            roundName: $roundId,
            place: '',
            ownName: '',
            startsAt: $day,
            day: $day,
            time: null,
            today: $offset === 0,
            toCome: $offset > 0,
            mayEdit: $state !== null,
            mayEnterResults: $state !== null,
            state: $state,
            entries: null,
            withResult: null,
            puzzles: new RoundPuzzlesNow([], null),
            timezone: 'UTC',
        );
    }
}
