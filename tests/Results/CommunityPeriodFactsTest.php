<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Results;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\CommunityPeriodFacts;
use SpeedPuzzling\Web\Value\CommunityPeriod;

/**
 * The fact cards' deltas (docs/features/home-feed/phase-1-community.md "Round 2"): against the previous window of the
 * same length, never where the numbers are hidden, never against a previous window below the privacy floor.
 */
final class CommunityPeriodFactsTest extends TestCase
{
    public function testVolumesChangeInPercentAndPeopleByDifference(): void
    {
        $facts = $this->facts(isWorld: true, puzzles: 112, prevPuzzles: 100, countries: 55, prevCountries: 52, newPuzzlers: 3, prevNewPuzzlers: 5);

        self::assertTrue($facts->hasComparison());
        self::assertSame(12, $facts->changePercent('puzzles'));
        self::assertSame(3, $facts->changeCount('countries'));
        self::assertSame(-2, $facts->changeCount('new_puzzlers'));
    }

    public function testNothingBeforeMeansNoPercent(): void
    {
        $facts = $this->facts(isWorld: true, puzzles: 10, prevPuzzles: 0);

        self::assertNull($facts->changePercent('puzzles'));
        self::assertSame(10, $facts->changeDifference('puzzles'));
    }

    public function testASmallPreviousValueChangesByDifferenceNotPercent(): void
    {
        // 49 puzzles before: "+51" rather than "+104 %"
        $facts = $this->facts(isWorld: true, puzzles: 100, prevPuzzles: 49);

        self::assertNull($facts->changePercent('puzzles'));
        self::assertSame(51, $facts->changeDifference('puzzles'));
        // 49 x 500 = 24,500 pieces before - below the pieces' floor too
        self::assertNull($facts->changePercent('pieces'));
        self::assertSame(25_500, $facts->changeDifference('pieces'));
        // 49 hours before
        self::assertNull($facts->changePercent('hours'));
        self::assertSame(51, $facts->changeDifference('hours'));

        self::assertSame(104, $this->facts(isWorld: true, puzzles: 102, prevPuzzles: 50)->changePercent('puzzles'));
    }

    public function testAPercentNeverHasMoreThanThreeDigits(): void
    {
        $facts = $this->facts(isWorld: true, puzzles: 1000, prevPuzzles: 50);

        self::assertNull($facts->changePercent('puzzles'), '+1900 %');
        self::assertSame(950, $facts->changeDifference('puzzles'));
        self::assertSame(999, $this->facts(isWorld: true, puzzles: 1099, prevPuzzles: 100)->changePercent('puzzles'));
        self::assertNull($this->facts(isWorld: true, puzzles: 1100, prevPuzzles: 100)->changePercent('puzzles'), '+1000 %');
    }

    public function testAllTimeHasNoComparison(): void
    {
        $facts = $this->facts(isWorld: true, puzzles: 10, prevPuzzles: null, period: CommunityPeriod::AllTime);

        self::assertFalse($facts->hasComparison());
        self::assertNull($facts->changePercent('puzzles'));
        self::assertNull($facts->changeCount('new_puzzlers'));
    }

    public function testACountryComparesOnlyAboveThePrivacyFloorOnBothSides(): void
    {
        $floor = CommunityPeriodFacts::PRIVACY_FLOOR;

        self::assertTrue($this->facts(isWorld: false, puzzles: 400, prevPuzzles: 300, puzzlers: $floor, prevPuzzlers: $floor)->hasComparison());
        // This period is hidden: no number, no delta
        self::assertFalse($this->facts(isWorld: false, puzzles: 40, prevPuzzles: 30, puzzlers: $floor - 1, prevPuzzlers: $floor)->hasComparison());
        // The previous window was one or two people's: a delta would give their activity away
        $hidden = $this->facts(isWorld: false, puzzles: 40, prevPuzzles: 3, puzzlers: $floor, prevPuzzlers: $floor - 1);
        self::assertNull($hidden->changePercent('puzzles'));
        self::assertNull($hidden->changeDifference('puzzles'));
    }

    private function facts(
        bool $isWorld,
        int $puzzles,
        null|int $prevPuzzles,
        int $puzzlers = 100,
        null|int $prevPuzzlers = 100,
        null|int $countries = null,
        null|int $prevCountries = null,
        int $newPuzzlers = 0,
        null|int $prevNewPuzzlers = 0,
        CommunityPeriod $period = CommunityPeriod::Month,
    ): CommunityPeriodFacts {
        $allTime = $period === CommunityPeriod::AllTime;

        return new CommunityPeriodFacts(
            period: $period,
            isWorld: $isWorld,
            periodStart: new DateTimeImmutable('2026-11-09 12:00:00'),
            periodEnd: new DateTimeImmutable('2026-12-09 12:00:00'),
            puzzles: $puzzles,
            pieces: $puzzles * 500,
            seconds: $puzzles * 3600,
            puzzlers: $puzzlers,
            countries: $countries,
            newPuzzlers: $newPuzzlers,
            busiestDay: null,
            busiestWeekday: null,
            busiestPuzzles: null,
            favouritePieces: null,
            favouritePiecesPuzzles: null,
            countryRank: null,
            worldPuzzles: 1000,
            worldCountries: 60,
            prevPuzzles: $prevPuzzles,
            prevPieces: $prevPuzzles === null ? null : $prevPuzzles * 500,
            prevSeconds: $prevPuzzles === null ? null : $prevPuzzles * 3600,
            prevPuzzlers: $allTime ? null : $prevPuzzlers,
            prevCountries: $prevCountries,
            prevNewPuzzlers: $allTime ? null : $prevNewPuzzlers,
        );
    }
}
