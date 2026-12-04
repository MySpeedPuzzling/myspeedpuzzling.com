<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueRoundCell;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringMode;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\AverageTimeScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PercentOfBestScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PercentOfMedianScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsFieldSizeScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsTableScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\TotalTimeScoring;
use SpeedPuzzling\Web\Value\CountBest;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;
use SpeedPuzzling\Web\Value\StandingDropTiming;

/**
 * Property-style checks of LeagueCalculator over seeded random leagues (no tie-breaks): the result does not depend on
 * the order of the cells, ranked rows come first in their direction with places shared only by equal totals (1, 2, 2,
 * 4), and under total time the total is exactly the sum of the kept weeks - as many as `required` says (S1's
 * CountBest::required(), one definition).
 */
final class LeagueCalculatorPropertiesTest extends TestCase
{
    use LeagueCalculatorTesting;

    /**
     * @return iterable<string, array{LeagueScoringMode, int}>
     */
    public static function leagues(): iterable
    {
        foreach ([new TotalTimeScoring(), new AverageTimeScoring(), new PointsFieldSizeScoring(), new PointsTableScoring(), new PercentOfBestScoring(), new PercentOfMedianScoring()] as $mode) {
            foreach ([11, 23, 37, 41] as $seed) {
                yield $mode->key() . ' #' . $seed => [$mode, $seed];
            }
        }
    }

    #[DataProvider('leagues')]
    public function testOrderingTiesAndDeterminism(LeagueScoringMode $mode, int $seed): void
    {
        mt_srand($seed);
        $counted = mt_rand(1, 5);
        $timing = $seed % 2 === 0 ? 'every_week' : 'at_end';
        $rules = self::rules(scoring: $mode, countParams: ['n' => 3, 'dropTiming' => $timing]);
        $input = self::randomLeague($counted);
        $result = self::compute($rules, $input);

        // Determinism: the cells in another order give the same result
        $shuffled = $input->cells;
        shuffle($shuffled);
        self::assertEquals($result, self::compute($rules, new LeagueInput($input->weeks, $input->divisions, $input->groups, $input->entrants, $shuffled)));
        self::assertEquals($result, self::compute($rules, $input));

        $table = self::table($result);
        $lowerIsBetter = $mode->lowerIsBetter([]);
        $required = CountBest::required(3, $counted, 5, StandingDropTiming::from($timing));
        $seenUnranked = false;
        $previous = null;

        foreach ($table->rows as $position => $row) {
            if ($row->rank === null) {
                $seenUnranked = true;

                continue;
            }

            self::assertFalse($seenUnranked, 'ranked rows come first');
            self::assertNotNull($row->total);

            if ($previous !== null) {
                self::assertTrue($lowerIsBetter ? $previous->total <= $row->total : $previous->total >= $row->total, 'ordered by total');
                self::assertSame($previous->total === $row->total ? $previous->rank : $position + 1, $row->rank, 'equal totals share a place, the next skips');
            } else {
                self::assertSame(1, $row->rank);
            }

            $previous = $row;
        }

        foreach ($table->rows as $row) {
            $kept = array_filter($row->cells, static fn ($cell): bool => $cell->value !== null && $cell->dropped === false);
            self::assertSame(count($kept), $row->kept);
            self::assertLessThanOrEqual(max($required, 0), $row->kept);

            if ($row->complete) {
                self::assertSame($required, $row->kept, 'a complete team keeps exactly the required weeks');
            }

            if ($mode instanceof TotalTimeScoring && $row->total !== null) {
                self::assertSame(array_sum(array_map(static fn ($cell): int => (int) $cell->value, $kept)), $row->total);
            }

            foreach ($row->cells as $weekId => $cell) {
                self::assertSame($cell->status === LeagueCellStatus::Dropped, $cell->dropped);
                self::assertSame(LeagueCellStatus::NotCounted === $cell->status, (int) substr((string) $weekId, 1) > $counted);
            }
        }
    }

    private static function randomLeague(int $counted): LeagueInput
    {
        $teams = ['aster', 'birch', 'cedar', 'dune', 'elm', 'fern'];
        $cells = [];

        foreach (range(1, 5) as $week) {
            foreach ($teams as $team) {
                $roll = mt_rand(1, 10);

                if ($roll === 1) {
                    continue;
                }

                // Coarse times, so ties happen
                $cells[] = $roll === 2
                    ? self::unfinished('w' . $week, $team, mt_rand(1, 49) * 10, puzzle: 'p' . mt_rand(1, 2))
                    : self::done('w' . $week, $team, 2400 + mt_rand(0, 8) * 100, 'p' . mt_rand(1, 2));

                if ($roll === 3) {
                    $cells[] = self::done('w' . $week, $team, 2400 + mt_rand(0, 8) * 100, 'p' . mt_rand(1, 2), round: 'w' . $week . '-second');
                }
            }
        }

        return self::input(self::weeks(5, $counted), array_map(static fn (string $team) => self::team($team), $teams), array_values(array_filter($cells, static fn (LeagueRoundCell $cell): bool => true)));
    }
}
