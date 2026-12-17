<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\Ranking;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
use SpeedPuzzling\Web\Results\League\Ranking\RankingLineInput;
use SpeedPuzzling\Web\Results\League\Ranking\RankingPersonInput;
use SpeedPuzzling\Web\Results\League\Ranking\RankingResolvedRules;
use SpeedPuzzling\Web\Results\League\Ranking\RankingRow;
use SpeedPuzzling\Web\Results\League\Ranking\RankingTable;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingCalculator;
use SpeedPuzzling\Web\Services\Leagues\Ranking\Rules\LastMonthsPeriod;
use SpeedPuzzling\Web\Services\Leagues\Rules\Count\BestNCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsFieldSizeScoring;
use SpeedPuzzling\Web\Value\League\Ranking\RankingEventCounts;
use SpeedPuzzling\Web\Value\League\Ranking\RankingLineStatus;
use SpeedPuzzling\Web\Value\League\Ranking\RankingTogether;

final class RankingCalculatorTest extends TestCase
{
    private const string TODAY = '2026-10-14';

    public function testTheBestOnesOfThePeriodAddUp(): void
    {
        $table = self::compute(self::rules(best: 2), [
            'robin' => [['2026-09-01', 50], ['2026-05-01', 80], ['2026-01-01', 70], ['2024-10-13', 999]],
            'kim' => [['2026-09-01', 60], ['2026-05-01', 60]],
        ]);

        self::assertSame(['1 robin 150 (2 of 3)', '2 kim 120 (2 of 2)'], self::described($table->ranked));
    }

    public function testTheFirstDayOfThePeriodCounts(): void
    {
        $table = self::compute(self::rules(), ['robin' => [['2024-10-14', 10]], 'kim' => [['2024-10-13', 20]]]);

        self::assertSame(['1 robin 10 (1 of 1)'], self::described($table->ranked));
        self::assertSame([], $table->notRanked);
    }

    public function testAPeriodEndingOnAShortMonthStartsOnItsLastDay(): void
    {
        $period = new LastMonthsPeriod();

        self::assertSame('2026-02-28', $period->firstDay(new DateTimeImmutable('2026-08-31'), ['months' => 6])->format('Y-m-d'));
        self::assertSame('2027-02-28', $period->firstDay(new DateTimeImmutable('2028-02-29'), ['months' => 12])->format('Y-m-d'));
        self::assertSame('2024-02-29', $period->firstDay(new DateTimeImmutable('2028-02-29'), ['months' => 48])->format('Y-m-d'));
    }

    public function testTheSamePointsShareAPlaceAndTheNextIsLeftOut(): void
    {
        $table = self::compute(self::rules(), ['a' => [['2026-09-01', 90]], 'b' => [['2026-09-01', 70]], 'c' => [['2026-08-01', 70]], 'd' => [['2026-09-01', 10]]]);

        self::assertSame([1, 2, 2, 4], array_column($table->ranked, 'place'));
    }

    public function testWhoeverHasFewerEventsThanNeededIsNotRankedYet(): void
    {
        $table = self::compute(self::rules(needed: 4), [
            'robin' => [['2026-09-01', 500], ['2026-08-01', 500]],
            'kim' => [['2026-09-01', 1], ['2026-08-01', 1], ['2026-07-01', 1], ['2026-06-01', 1]],
            'zoe' => [['2026-09-01', 1], ['2026-08-01', 1], ['2026-07-01', 1]],
        ]);

        self::assertSame(['1 kim 4 (4 of 4)'], self::described($table->ranked));
        self::assertSame(['zoe' => 1, 'robin' => 2], array_column($table->notRanked, 'toGo', 'personId'));
        self::assertNull($table->notRanked[0]->place);
    }

    public function testTheAverageOfTheEventsThatCount(): void
    {
        $table = self::compute(self::rules(best: 3, together: RankingTogether::Average), ['robin' => [['2026-09-01', 50], ['2026-08-01', 101]]]);

        self::assertSame(7550, $table->ranked[0]->total);
    }

    public function testALineForSeveralEventsCountsWithAsManyAsFit(): void
    {
        $lines = [new RankingLineInput('old', '2026-01-01', 60000, 6), new RankingLineInput('new', '2026-09-01', 15000)];
        $rules = self::rules(best: 4, needed: 5);

        $row = RankingCalculator::compute($rules, [new RankingPersonInput('robin', $lines)], new DateTimeImmutable(self::TODAY))->ranked[0];
        // 150 for the new one, 3 of the 6 old ones at 100 each
        self::assertSame([45000, 7, 4], [$row->total, $row->played, $row->counted]);

        $verdicts = RankingCalculator::verdicts($rules, $lines, new DateTimeImmutable(self::TODAY));
        self::assertSame([RankingLineStatus::PartlyCounted, 3], [$verdicts['old']->status, $verdicts['old']->events]);
        self::assertSame(RankingLineStatus::Counted, $verdicts['new']->status);
    }

    public function testEveryLineSaysWhetherItCounts(): void
    {
        $verdicts = RankingCalculator::verdicts(self::rules(best: 1), [
            new RankingLineInput('newer', '2026-09-02', 5000),
            new RankingLineInput('equal', '2026-09-01', 5000),
            new RankingLineInput('old', '2020-01-01', 9000),
        ], new DateTimeImmutable(self::TODAY));

        // Of two equal ones the later
        self::assertSame([RankingLineStatus::Counted, RankingLineStatus::NotAmongBest, RankingLineStatus::OlderThanPeriod], [$verdicts['newer']->status, $verdicts['equal']->status, $verdicts['old']->status]);
    }

    public function testAnEventCountsOnceWithTheBestRoundOfIt(): void
    {
        $lines = [
            new RankingLineInput('morning', '2026-09-01', 3000, eventKey: 'cup'),
            new RankingLineInput('final', '2026-09-02', 5000, eventKey: 'cup'),
            new RankingLineInput('other', '2026-06-01', 2000, eventKey: 'open'),
        ];
        $once = self::rules(best: 2, needed: 3);
        $today = new DateTimeImmutable(self::TODAY);

        // The minimum counts events as well
        $row = RankingCalculator::compute($once, [new RankingPersonInput('robin', $lines)], $today)->notRanked[0];
        self::assertSame([7000, 2, 1], [$row->total, $row->played, $row->toGo]);
        $verdicts = RankingCalculator::verdicts($once, $lines, $today);
        self::assertSame([RankingLineStatus::OtherRound, RankingLineStatus::Counted, RankingLineStatus::Counted], [$verdicts['morning']->status, $verdicts['final']->status, $verdicts['other']->status]);

        $every = self::rules(best: 2, needed: 3, eventCounts: RankingEventCounts::EveryRound);
        $row = RankingCalculator::compute($every, [new RankingPersonInput('robin', $lines)], $today)->ranked[0];
        self::assertSame([8000, 3], [$row->total, $row->played]);
        $verdicts = RankingCalculator::verdicts($every, $lines, $today);
        self::assertSame([RankingLineStatus::Counted, RankingLineStatus::NotAmongBest], [$verdicts['morning']->status, $verdicts['other']->status]);
    }

    /**
     * @param array<string, list<array{string, int}>> $people
     */
    private static function compute(RankingResolvedRules $rules, array $people): RankingTable
    {
        $inputs = [];

        foreach ($people as $personId => $lines) {
            $inputs[] = new RankingPersonInput($personId, array_map(static fn (array $line): RankingLineInput => new RankingLineInput($personId . $line[0], $line[0], $line[1] * 100), $lines));
        }

        return RankingCalculator::compute($rules, $inputs, new DateTimeImmutable(self::TODAY));
    }

    private static function rules(int $months = 24, null|int $best = null, int $needed = 0, RankingTogether $together = RankingTogether::Sum, RankingEventCounts $eventCounts = RankingEventCounts::Once): RankingResolvedRules
    {
        return new RankingResolvedRules(
            new LeagueResolvedRule(new PointsFieldSizeScoring(), []),
            new LeagueResolvedRule(new LastMonthsPeriod(), ['months' => $months]),
            new LeagueResolvedRule(new BestNCountPolicy(), ['n' => $best, 'minWeeks' => $needed, 'dropTiming' => 'every_week']),
            $together,
            eventCounts: $eventCounts,
        );
    }

    /**
     * @param list<RankingRow> $rows
     *
     * @return list<string>
     */
    private static function described(array $rows): array
    {
        return array_map(static fn (RankingRow $row): string => sprintf('%d %s %s (%d of %d)', $row->place, $row->personId, $row->total / 100, $row->counted, $row->played), $rows);
    }
}
