<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Model;

use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecord;
use SpeedPuzzling\Web\Value\OwnRecordInputs;
use SpeedPuzzling\Web\Value\OwnRecordPart;
use SpeedPuzzling\Web\Value\OwnRecordRow;

/**
 * Compares v12 with the base it moves on the same solves (OwnRecordRecalculator::evaluate()): the mean miss, how good the
 * ranges are (pinball loss of their four ends) and how often the 50 % and 80 % ranges hold - everything, the long gaps and
 * the solves around a break from puzzling.
 */
final class OwnRecordEvaluation
{
    private const array LEVELS = [0.10, 0.25, 0.75, 0.90];

    /** @var array<string, array{n: int, base: list<float>, v12: list<float>}> */
    private array $groups = [];

    public function add(OwnRecordRow $row, OwnRecordInputs $inputs, OwnRecordPart $part): void
    {
        $base = new TimePredictionResult($row->predicted, $row->low50, $row->high50, $row->difficulty ?? 0.0, $row->gapDays !== null, range80LowSeconds: $row->low80, range80HighSeconds: $row->high80, kIndices: $row->solvers);
        $sums = [self::measure($row->seconds, $base), self::measure($row->seconds, $part->apply($base, $inputs, $row->gapDays))];

        foreach (self::groupsOf($row, $inputs) as $group) {
            $this->groups[$group] ??= ['n' => 0, 'base' => [0.0, 0.0, 0.0, 0.0], 'v12' => [0.0, 0.0, 0.0, 0.0]];
            $this->groups[$group]['n']++;

            foreach (['base', 'v12'] as $index => $model) {
                $this->groups[$group][$model] = self::sum($this->groups[$group][$model], $sums[$index]);
            }
        }
    }

    /**
     * @param list<float> $sums
     * @param list<float> $values
     * @return list<float>
     */
    private static function sum(array $sums, array $values): array
    {
        foreach ($values as $index => $value) {
            $sums[$index] = ($sums[$index] ?? 0.0) + $value;
        }

        return array_values($sums);
    }

    /**
     * @return list<array<string, int|float|string>>
     */
    public function rows(): array
    {
        $rows = [];

        foreach ($this->groups as $group => ['n' => $n, 'base' => $base, 'v12' => $v12]) {
            $percent = static fn (float $was, float $is): string => $was > 0.0 ? sprintf('%+.2f %%', 100 * ($is / $was - 1)) : '-';
            $held = static fn (array $sums): string => sprintf('%.1f / %.1f', 100 * $sums[2] / $n, 100 * $sums[3] / $n);
            $rows[] = ['group' => $group, 'n' => $n, 'miss' => $percent($base[0], $v12[0]), 'ranges' => $percent($base[1], $v12[1]), 'base holds 50 / 80' => $held($base), 'v12 holds 50 / 80' => $held($v12)];
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private static function groupsOf(OwnRecordRow $row, OwnRecordInputs $inputs): array
    {
        return array_keys(array_filter([
            'all' => true,
            '60+ days since the puzzle' => ($row->gapDays ?? 0) >= OwnRecordPart::LONG_GAP_DAYS,
            'away ' . OwnRecord::BREAK_DAYS . '+ days' => ($inputs->awayDays ?? 0) >= OwnRecord::BREAK_DAYS,
            'soon after a break' => $inputs->returning > 0.1,
            'unusual first try' => $row->gapDays === null && OwnRecordPart::isUnusual($row->solvers, $row->difficulty),
        ]));
    }

    /**
     * Also v13's evaluation (UsualChangeEvaluation).
     *
     * @return list<float> the size of the miss, the pinball loss, whether the 50 % and the 80 % range hold
     */
    public static function measure(int $seconds, TimePredictionResult $prediction): array
    {
        $ends = [$prediction->range80LowSeconds ?? $prediction->rangeLowSeconds, $prediction->rangeLowSeconds, $prediction->rangeHighSeconds, $prediction->range80HighSeconds ?? $prediction->rangeHighSeconds];
        $loss = 0.0;

        foreach (self::LEVELS as $index => $level) {
            $difference = log($seconds / $ends[$index]);
            $loss += max($level * $difference, ($level - 1.0) * $difference);
        }

        return [
            abs(OwnRecord::miss($seconds, $prediction->predictedSeconds)),
            $loss,
            $seconds >= $ends[1] && $seconds <= $ends[2] ? 1.0 : 0.0,
            $seconds >= $ends[0] && $seconds <= $ends[3] ? 1.0 : 0.0,
        ];
    }
}
