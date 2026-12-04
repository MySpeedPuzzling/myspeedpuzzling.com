<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value\League;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\League\LeagueLock;
use SpeedPuzzling\Web\Value\League\LeagueSlug;
use SpeedPuzzling\Web\Value\League\LeagueWeekRoundSetting;
use SpeedPuzzling\Web\Value\League\LeagueWeeksVersion;
use SpeedPuzzling\Web\Value\League\LeagueWeekSetting;

final class LeagueValuesTest extends TestCase
{
    public function testTheLockKeyIsPerLeagueCaseIgnored(): void
    {
        self::assertSame('league:018d0060-0000-0000-0000-00000000000a', LeagueLock::key('018D0060-0000-0000-0000-00000000000A'));
    }

    public function testSlugs(): void
    {
        self::assertSame('winter-pairs-league-2027', LeagueSlug::fromName('Winter Pairs League 2027!'));
        self::assertSame('cafe-puzzle-league', LeagueSlug::fromName('Café Puzzle League'));
        self::assertSame('league', LeagueSlug::fromName('!!!'));
        self::assertLessThanOrEqual(LeagueSlug::MAX_LENGTH, strlen(LeagueSlug::withSuffix(LeagueSlug::fromName(str_repeat('long name ', 30)), 199)));
        self::assertSame('winter', LeagueSlug::withSuffix('winter', 1));
        self::assertSame('winter-3', LeagueSlug::withSuffix('winter', 3));

        self::assertTrue(LeagueSlug::isValid('winter-pairs-2027'));
        self::assertFalse(LeagueSlug::isValid('Winter'));
        self::assertFalse(LeagueSlug::isValid('winter--pairs'));
        self::assertFalse(LeagueSlug::isValid('-winter'));
        self::assertFalse(LeagueSlug::isValid(''));
        self::assertFalse(LeagueSlug::isValid(str_repeat('a', 101)));
    }

    public function testTheWeeksVersionFollowsTheContentNotTheOrderOfAWeeksRounds(): void
    {
        $a = new LeagueWeekRoundSetting('018d0060-0000-0000-0000-000000000101', '018d0060-0000-0000-0000-000000000402');
        $b = new LeagueWeekRoundSetting('018d0060-0000-0000-0000-000000000151', '018d0060-0000-0000-0000-000000000402', makeUp: true);
        $week = static fn (array $rounds, bool $counts = true): LeagueWeekSetting => new LeagueWeekSetting('018d0060-0000-0000-0000-000000000411', null, new DateTimeImmutable('2027-01-18'), $counts, $rounds);

        $version = LeagueWeeksVersion::of([$week([$a, $b])]);

        self::assertSame($version, LeagueWeeksVersion::of([$week([$b, $a])]));
        self::assertSame(32, strlen($version));
        self::assertNotSame($version, LeagueWeeksVersion::of([$week([$a])]));
        self::assertNotSame($version, LeagueWeeksVersion::of([$week([$a, $b], counts: false)]));
        self::assertNotSame($version, LeagueWeeksVersion::of([]));
    }
}
