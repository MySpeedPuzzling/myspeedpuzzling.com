<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value\League;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueGroupRule;
use SpeedPuzzling\Web\Value\League\LeagueMissedWeek;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueScoring;
use SpeedPuzzling\Web\Value\League\LeagueTieBreak;
use SpeedPuzzling\Web\Value\StandingOrder;

final class LeagueRulesTest extends TestCase
{
    public function testTheDefaultsAreThePlansTable(): void
    {
        self::assertSame([
            'v' => 1,
            'scoring' => 'total_time',
            'countBest' => null,
            'missedWeek' => 'not_counted',
            'penaltySecondsPerPiece' => 0,
            'penaliseFinishedMissing' => false,
            'order' => 'finished_rounds_first',
            'pointsTable' => null,
            'tieBreak' => 'none',
            'groupRule' => 'avg_top_k',
            'groupTopK' => 5,
            'showVsExpected' => false,
            'showMostImproved' => false,
        ], new LeagueRules()->toArray());

        self::assertSame([25, 18, 15, 12, 10, 8, 6, 4, 2, 1], new LeagueRules()->effectivePointsTable());
        self::assertTrue(new LeagueRules()->lowerIsBetter());
        self::assertFalse(new LeagueRules(scoring: LeagueScoring::PercentOfBest)->lowerIsBetter());
    }

    public function testItRoundTrips(): void
    {
        $rules = new LeagueRules(
            scoring: LeagueScoring::PointsTable,
            countBest: 4,
            missedWeek: LeagueMissedWeek::TimeLimit,
            penaltySecondsPerPiece: 6,
            penaliseFinishedMissing: true,
            order: StandingOrder::TotalOnly,
            pointsTable: [10, 8, 8, 5, 0],
            tieBreak: LeagueTieBreak::BestWeek,
            groupRule: LeagueGroupRule::PointsSum,
            groupTopK: null,
            showVsExpected: true,
            showMostImproved: true,
        );

        self::assertEquals($rules, LeagueRules::fromArray($rules->toArray()));
        self::assertSame($rules->toArray(), LeagueRules::fromArray(json_decode((string) json_encode($rules->toArray()), true))->toArray());
        self::assertSame([10, 8, 8, 5, 0], $rules->effectivePointsTable());

        $standingRules = $rules->standingRules();
        self::assertSame(6, $standingRules->penaltySecondsPerPiece);
        self::assertSame(StandingOrder::TotalOnly, $standingRules->order);
        self::assertTrue($standingRules->penaliseFinishedMissing);
    }

    /**
     * A setting added later needs no migration: a stored row without it reads with its default
     */
    public function testMissingKeysTakeTheirDefault(): void
    {
        $rules = LeagueRules::fromArray(['v' => 1, 'scoring' => 'average_time']);

        self::assertSame(LeagueScoring::AverageTime, $rules->scoring);
        self::assertNull($rules->countBest);
        self::assertSame(5, $rules->groupTopK);
        self::assertEquals(new LeagueRules(), LeagueRules::fromArray([]));
    }

    /**
     * @param array<mixed> $data
     */
    #[DataProvider('invalid')]
    public function testItRefusesOutOfRangeAndWrongTypes(array $data, string $field): void
    {
        try {
            LeagueRules::fromArray($data);
            self::fail('InvalidLeagueRules expected');
        } catch (InvalidLeagueRules $exception) {
            self::assertSame($field, $exception->field);
        }
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function invalid(): iterable
    {
        yield 'countBest 0' => [['countBest' => 0], 'countBest'];
        yield 'countBest 61' => [['countBest' => 61], 'countBest'];
        yield 'countBest as text' => [['countBest' => '4'], 'countBest'];
        yield 'negative penalty' => [['penaltySecondsPerPiece' => -1], 'penaltySecondsPerPiece'];
        yield 'penalty over the standings maximum' => [['penaltySecondsPerPiece' => 601], 'penaltySecondsPerPiece'];
        yield 'empty points table' => [['pointsTable' => []], 'pointsTable'];
        yield 'points table going up' => [['pointsTable' => [10, 12]], 'pointsTable'];
        yield 'negative points' => [['pointsTable' => [3, -1]], 'pointsTable'];
        yield 'points as text' => [['pointsTable' => ['10']], 'pointsTable'];
        yield 'points table of 51 places' => [['pointsTable' => array_fill(0, 51, 1)], 'pointsTable'];
        yield 'groupTopK 0' => [['groupTopK' => 0], 'groupTopK'];
        yield 'groupTopK 51' => [['groupTopK' => 51], 'groupTopK'];
        yield 'every team only for points' => [['groupTopK' => null, 'groupRule' => 'avg_top_k'], 'groupTopK'];
        yield 'unknown scoring' => [['scoring' => 'fastest'], 'scoring'];
        yield 'unknown missed week' => [['missedWeek' => 'zero'], 'missedWeek'];
        yield 'bool as text' => [['showVsExpected' => 'yes'], 'showVsExpected'];
    }

    public function testTheLimitsAreAccepted(): void
    {
        $rules = LeagueRules::fromArray(['countBest' => 60, 'groupTopK' => 50, 'pointsTable' => array_fill(0, 50, 1), 'penaltySecondsPerPiece' => 600]);

        self::assertSame(60, $rules->countBest);
        self::assertSame(50, $rules->groupTopK);
        self::assertCount(50, $rules->effectivePointsTable());
    }
}
