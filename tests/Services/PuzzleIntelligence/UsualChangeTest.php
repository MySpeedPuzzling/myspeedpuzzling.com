<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\UsualChangeFitter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChange;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChangeHistory;
use SpeedPuzzling\Web\Value\PredictedSolve;
use SpeedPuzzling\Web\Value\UsualChangeModel;

/**
 * v13's definition (README "Candidate v13") without a database.
 */
final class UsualChangeTest extends TestCase
{
    private const float DAY = 86400.0;

    public function testAPlayerWithoutRepeatsHasOnlyEverybodysUsualChange(): void
    {
        // 45 days since the only solve (a second try), v12 expects 4 % less than last time, v7 less still
        self::assertSame(3, UsualChange::kind(45.0, 1));
        $terms = UsualChange::terms([], 3, -0.04, 0.02, [0.0, 0.0, 0.0, -0.10, 0.0, 0.0]);
        self::assertEqualsWithDelta([1.0, -0.06, 0.0, 0.0, 0.0, 0.02], $terms, 1e-9);
    }

    /**
     * Ten repeats at -25 % where everybody's is -10 %: the player's usual change lies between the two, and the pull is toward
     * a faster time. The slope: v12 was too slow whenever it expected less than usual, so it is positive.
     */
    public function testThePlayersOwnChangeIsShrunkAndItsDirectionKept(): void
    {
        $history = new UsualChangeHistory();
        $seconds = 10000.0;
        $history->add('puzzle', 10000, 0.0, 0.0, null, null);

        for ($i = 1; $i <= 10; $i++) {
            $seconds *= exp(-0.25);
            $history->add('puzzle', (int) round($seconds), $i * 20 * self::DAY, $i * 20 * self::DAY, (int) round($seconds * exp(0.2)), (int) round($seconds * exp(0.2)));
        }

        $last = $history->last('puzzle', 220 * self::DAY, 220 * self::DAY);
        self::assertNotNull($last);
        self::assertSame(11, $last->solves);
        self::assertEqualsWithDelta(20.0, $last->gapDays, 1e-9);
        $known = $history->known($last, 220 * self::DAY, 220 * self::DAY);
        self::assertCount(10, $known);
        $terms = UsualChange::terms($known, 0, -0.05, 0.0, [-0.10, -0.10, 0.0, 0.0, 0.0, 0.0]);
        self::assertLessThan(0.0, $terms[1]);
        self::assertLessThan(0.0, $terms[2]);
        self::assertSame(0.0, $terms[3]);
        self::assertLessThan(0.0, $terms[4], 'Misses below v12 whenever it expected a small change: the own slope pulls the same way');
    }

    /**
     * Only what lay strictly before and was recorded no later is known, and the long gaps have a memory of their own.
     */
    public function testWhatIsKnown(): void
    {
        $history = new UsualChangeHistory();
        $history->add('a', 1000, 0.0, 0.0, null, null);
        $history->add('a', 900, 10 * self::DAY, 10 * self::DAY, 950, 960);
        $history->add('a', 800, 100 * self::DAY, 100 * self::DAY, 850, 860);
        $history->add('a', 700, 110 * self::DAY, 500 * self::DAY, 750, 760);

        $short = $history->last('a', 111 * self::DAY, 111 * self::DAY);
        self::assertNotNull($short);
        self::assertSame([800, 3], [$short->seconds, $short->solves], 'The one recorded later is not known yet');
        self::assertCount(1, $history->known($short, 111 * self::DAY, 111 * self::DAY));
        $long = $history->last('a', 200 * self::DAY, 200 * self::DAY);
        self::assertNotNull($long);
        self::assertSame([4], array_map(static fn ($repeat): int => $repeat->kind, $history->known($long, 200 * self::DAY, 200 * self::DAY)));
        self::assertNull($history->last('a', 0.0, 0.0), 'A solve at the very same moment is no earlier one');
        self::assertNull($history->last('b', 200 * self::DAY, 200 * self::DAY));
    }

    /**
     * The fit finds what was put in: v12 halfway between the last time and what really happened in players who always get
     * 20 % faster. Too few rows of one group: no fit. And an unsound or incomplete model is refused.
     */
    public function testTheFitMovesV12TowardWhatHappens(): void
    {
        $solves = static function (): iterable {
            foreach (range(1, 60) as $player) {
                foreach ([[0, 10, 900], [1, 40, 500], [2, 90, 300]] as [$puzzle, $gap, $start]) {
                    $seconds = 9000.0;

                    for ($i = 0; $i < ($gap === 90 ? 14 : 12); $i++) {
                        $moment = ($start + $i * $gap) * self::DAY;
                        $noise = 0.02 * sin($player * 7 + $i * 3 + $puzzle);
                        $now = $i === 0 ? $seconds : $seconds * exp(-0.2 + $noise);
                        $solves[] = new PredictedSolve("p{$player}", "{$puzzle}", max(1, (int) round($now)), $moment, $moment, $i > 0 ? max(1, (int) round($seconds * exp(-0.1))) : null, $i > 0 ? max(1, (int) round($seconds * exp(-0.1))) : null, 1, 1, 1, 1);
                        $seconds = $now;
                    }
                }

                // Second tries after a long gap, each on a puzzle of its own
                for ($i = 0; $i < 10; $i++) {
                    $solves[] = new PredictedSolve("p{$player}", "s{$i}", 5000, $i * self::DAY, $i * self::DAY, null, null);
                    $solves[] = new PredictedSolve("p{$player}", "s{$i}", 4100, (800 + $i) * self::DAY, (800 + $i) * self::DAY, 4500, 4500);
                }

                usort($solves, static fn (PredictedSolve $a, PredictedSolve $b): int => $a->solved <=> $b->solved);

                yield from $solves;
                $solves = [];
            }
        };

        $until = 1400 * self::DAY;
        self::assertNull((new UsualChangeFitter(minimumRows: 50))->fit($solves, 1 * self::DAY), 'Nothing solved by then');
        $model = (new UsualChangeFitter(minimumRows: 50))->fit($solves, 1000 * self::DAY);
        self::assertNotNull($model);
        self::assertLessThan(-0.1, $model->usual[0]);
        self::assertEquals($model, UsualChangeModel::fromArray((array) json_decode((string) json_encode($model->toArray()), true)));
        $errors = ['v12' => 0.0, 'v13' => 0.0];

        foreach (UsualChangeFitter::repeats($solves()) as [$solve, $last, $known]) {
            if ($solve->solved >= 1000 * self::DAY && $solve->solved < $until && $solve->v12 !== null && $solve->v7 !== null) {
                $v12 = new \SpeedPuzzling\Web\Results\TimePredictionResult($solve->v12, $solve->v12, $solve->v12, 0.0, true);
                $errors['v12'] += abs(log($solve->seconds / $solve->v12));
                $errors['v13'] += abs(log($solve->seconds / $model->apply($v12, $solve->v7, $last, $known)->predictedSeconds));
            }
        }

        self::assertGreaterThan(0.0, $errors['v12']);
        self::assertLessThan(0.5 * $errors['v12'], $errors['v13']);
    }

    public function testAnUnsoundOrIncompleteModelIsRefused(): void
    {
        $sound = ['usual' => array_fill(0, UsualChange::KINDS, -0.1), 'coefficients' => array_fill_keys(UsualChange::GROUPS, array_fill_keys(UsualChangeModel::TERMS, 0.01))];
        self::assertNull(UsualChangeModel::fromArray($sound)?->problem());

        $broken = $sound;
        $broken['coefficients']['later_60']['own_slope'] = 2.5;
        self::assertSame('later_60: own_slope 2.500', UsualChangeModel::fromArray($broken)?->problem());
        $broken['coefficients']['later_60']['own_slope'] = NAN;
        self::assertNotNull((new UsualChangeModel($broken['usual'], $broken['coefficients']))->problem());
        $broken = $sound;
        $broken['coefficients']['under_30']['intercept'] = 0.05;
        self::assertSame('under_30: intercept 0.050', UsualChangeModel::fromArray($broken)?->problem());
        unset($broken['coefficients']['under_30']['intercept']);
        self::assertNull(UsualChangeModel::fromArray($broken));
        self::assertNull(UsualChangeModel::fromArray(['usual' => [0.1]] + $sound));
    }
}
