<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Model;

use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChange;
use SpeedPuzzling\Web\Value\LastSolve;
use SpeedPuzzling\Web\Value\PastRepeat;
use SpeedPuzzling\Web\Value\PredictedSolve;
use SpeedPuzzling\Web\Value\UsualChangeModel;

/**
 * Compares v13 with v12 on the same repeats (UsualChangeRecalculator::evaluate()): the mean miss, how good the ranges are
 * (pinball loss of their four ends) and how often the 50 % and 80 % ranges hold - everything, and per gap group.
 */
final class UsualChangeEvaluation
{
    /** @var array<string, array{n: int, v12: list<float>, v13: list<float>}> */
    private array $groups = [];

    /**
     * @param list<PastRepeat> $known
     */
    public function add(PredictedSolve $solve, LastSolve $last, array $known, UsualChangeModel $model): void
    {
        if ($solve->v12 === null || $solve->v7 === null || $solve->low80 === null || $solve->low50 === null || $solve->high50 === null || $solve->high80 === null) {
            return;
        }

        $v12 = new TimePredictionResult($solve->v12, $solve->low50, $solve->high50, 0.0, true, range80LowSeconds: $solve->low80, range80HighSeconds: $solve->high80);
        $measured = [
            'v12' => OwnRecordEvaluation::measure($solve->seconds, $v12),
            'v13' => OwnRecordEvaluation::measure($solve->seconds, $model->apply($v12, $solve->v7, $last, $known)),
        ];

        foreach (['all', UsualChange::group(UsualChange::kind($last->gapDays, $last->solves))] as $group) {
            $this->groups[$group] ??= ['n' => 0, 'v12' => [0.0, 0.0, 0.0, 0.0], 'v13' => [0.0, 0.0, 0.0, 0.0]];
            $this->groups[$group]['n']++;

            foreach ($measured as $name => $values) {
                $this->groups[$group][$name] = array_map(static fn (float $sum, float $value): float => $sum + $value, $this->groups[$group][$name], $values);
            }
        }
    }

    /**
     * @return list<array<string, int|float|string>>
     */
    public function rows(): array
    {
        $rows = [];

        foreach ($this->groups as $group => ['n' => $n, 'v12' => $v12, 'v13' => $v13]) {
            $percent = static fn (float $was, float $is): string => $was > 0.0 ? sprintf('%+.2f %%', 100 * ($is / $was - 1)) : '-';
            $held = static fn (array $sums): string => sprintf('%.1f / %.1f', 100 * $sums[2] / $n, 100 * $sums[3] / $n);
            $rows[] = ['group' => $group, 'n' => $n, 'miss' => $percent($v12[0], $v13[0]), 'ranges' => $percent($v12[1], $v13[1]), 'v12 holds 50 / 80' => $held($v12), 'v13 holds 50 / 80' => $held($v13)];
        }

        return $rows;
    }
}
