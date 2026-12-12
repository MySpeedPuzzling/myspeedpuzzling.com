<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Group;

use InvalidArgumentException;
use SpeedPuzzling\Web\Value\GroupModelParameters;

/**
 * The pair/team model on an honest time split (`myspeedpuzzling:evaluate-group-predictions --fit-before=`): fitted on
 * the results solved before the cut, every result from the cut on predicted as of its moment (its pair/team's
 * earlier results, its members' paces and the puzzle's difficulty before it - nothing later). Per group of results: the
 * error (mean |ln actual ÷ predicted|), the median bias, the windows' hits and median width; next to it the
 * coordination rule with the model's buckets alone (no synergy, no offsets, no own earlier time) and the reference -
 * GroupExpectation's rule as of the solve, on the results it can predict (every member known, a rated puzzle) with the
 * model's error on the same results. And the synergy's reliability: the split-half correlation of the pairs'/teams'
 * mean residual against the as-of coordination rule. Pure.
 *
 * The groups (slices) rest only on the result itself - its first-try flag, size, the pair/team's earlier results,
 * unknown members, who knew the puzzle, the difficulty's source, event, an own earlier time on the puzzle - never on a
 * fit, so every variant (v1, v2, v2 without a part) is measured on exactly the same results. Only "rough" / "firm"
 * (v2's flag) depends on the variant.
 *
 * Variants: `v1`, `v2` (every v2 part on), `shipped` (v2 without GroupPredictionModel::KILLED_PARTS), `v3` (the shipped
 * v2 corrected by model v3's terms, without GroupPredictionModel::V3_KILLED_PARTS - README "Model v3"), each optionally
 * followed by `-<part>` for every part switched off (`v2-puzzle-sizes`, `v3-corr_team`).
 */
final class GroupPredictionEvaluator
{
    public const int RELIABILITY_MINIMUM_RESULTS = 8;

    public const string SHIPPED = 'shipped';

    /** The slices over first tries and repeats together, in the order they are printed after "all" */
    public const array OVERALL_DIMENSIONS = ['size', 'unknown members', 'guest'];

    /** The slices' dimensions in the order they are printed */
    private const array DIMENSIONS = ['size', 'experience', 'unknown members', 'knowers', 'difficulty', 'event', 'own earlier time', 'rough'];

    public function __construct(
        private readonly GroupPredictionModel $model = new GroupPredictionModel(),
    ) {
    }

    /**
     * @param list<string> $extraOff switched off in every variant but v1
     * @return array{version: int, off: list<string>}
     */
    public static function variant(string $spec, array $extraOff = []): array
    {
        $parts = explode('-', $spec);
        $base = array_shift($parts);
        $unknown = array_diff($parts, GroupModelParameters::PARTS);

        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf('Unknown part(s) %s in variant %s', implode(', ', $unknown), $spec));
        }

        return match ($base) {
            'v1' => ['version' => 1, 'off' => array_values(array_unique([...$parts, ...$extraOff]))],
            'v2' => ['version' => 2, 'off' => array_values(array_unique([...$parts, ...$extraOff]))],
            self::SHIPPED => ['version' => GroupPredictionModel::MODEL_VERSION, 'off' => array_values(array_unique([...GroupPredictionModel::KILLED_PARTS, ...$parts, ...$extraOff]))],
            'v3' => ['version' => 3, 'off' => array_values(array_unique([...GroupPredictionModel::KILLED_PARTS, ...GroupPredictionModel::V3_KILLED_PARTS, ...$parts, ...$extraOff]))],
            default => throw new InvalidArgumentException(sprintf('Unknown variant %s - v1, v2, %s or v3, then -<part>…', $spec, self::SHIPPED)),
        };
    }

    /**
     * @param list<string> $off
     * @param null|array<string, array{0: int, 1: int, 2: int, 3: int, 4: int}> $live time id => stored live prediction (seconds: centre, 50 % low, 50 % high, 80 % low, 80 % high)
     * @param null|GroupModelParameters $v2Base a version 3 variant: the v2 fit of the same cut and v2 parts to correct (v2 is not fitted again - the same base)
     * @return array{parameters: GroupModelParameters, groups: array<string, array<string, null|int|float>>, reliability: array<string, array<string, null|int|float>>, live: array<string, array<string, null|int|float>>}
     */
    public function evaluate(GroupResultSet $set, float $cut, null|float $until, float $tau, array $off = [], int $modelVersion = GroupPredictionModel::MODEL_VERSION, null|array $live = null, bool $reliability = true, null|GroupModelParameters $v2Base = null): array
    {
        $parameters = $modelVersion >= 3 && $v2Base !== null
            ? $this->model->correctFrom($set, $cut, $v2Base, $off)
            : $this->model->fit($set, $cut, $tau, $off, $modelVersion);
        $replay = $this->model->replay($set, $parameters);
        $ownEarlier = self::ownEarlier($set);

        /** @var array<string, list<int>> $groups */
        $groups = [];
        /** @var array<string, list<int>> $liveGroups */
        $liveGroups = [];

        for ($i = 0, $count = $set->count(); $i < $count; $i++) {
            if ($replay->centre[$i] === null || $set->solved[$i] < $cut || ($until !== null && $set->solved[$i] >= $until)) {
                continue;
            }

            $slices = self::groupsOf($set, $replay, $ownEarlier, $i);

            foreach ($slices as $group) {
                $groups[$group][] = $i;
            }

            if ($live !== null && isset($live[$set->id[$i]])) {
                foreach ($slices as $group) {
                    $liveGroups[$group][] = $i;
                }
            }
        }

        $metrics = [];

        foreach (self::order(array_keys($groups)) as $group) {
            $metrics[$group] = self::metrics($set, $replay, $groups[$group]);
        }

        $liveMetrics = [];

        if ($live !== null) {
            foreach (self::order(array_keys($liveGroups)) as $group) {
                $liveMetrics[$group] = self::liveMetrics($set, $replay, $live, $liveGroups[$group]);
            }
        }

        return [
            'parameters' => $parameters,
            'groups' => $metrics,
            'reliability' => $reliability ? self::reliability($set, $this->model->replay($set, $parameters, withWindows: false)) : [],
            'live' => $liveMetrics,
        ];
    }

    /**
     * Per result: whether the same pair/team had a predictable result on the puzzle before (a repeat that can start from
     * its own earlier time) - whatever a variant does with it.
     *
     * @return list<bool>
     */
    private static function ownEarlier(GroupResultSet $set): array
    {
        $own = [];
        $seen = [];

        for ($i = 0, $count = $set->count(); $i < $count; $i++) {
            $key = $set->team[$i] . '|' . $set->puzzle[$i];
            $own[] = $set->first[$i] === false && isset($seen[$key]);

            if ($set->isPredictable($i)) {
                $seen[$key] = true;
            }
        }

        return $own;
    }

    /**
     * @param list<bool> $ownEarlier
     * @return list<string>
     */
    private static function groupsOf(GroupResultSet $set, GroupReplay $replay, array $ownEarlier, int $i): array
    {
        $prefix = $set->first[$i] ? 'first' : 'repeats';
        $slices = [
            'all',
            'size ' . min(4, $set->members[$i]) . ($set->members[$i] >= 4 ? '+' : ''),
            'unknown members ' . ($set->unknown[$i] >= 2 ? '2+' : (string) $set->unknown[$i]),
            'guest ' . ($set->guests($i) > 0 ? 'yes' : 'no'),
            $set->first[$i] ? 'first tries' : 'repeats',
            $prefix . ': size ' . GroupPredictionModel::sizeLabel($set->members[$i]),
            $prefix . ': experience ' . GroupPredictionModel::experienceBucket($replay->experience[$i]),
            $prefix . ': unknown members ' . ($set->unknown[$i] >= 2 ? '2+' : (string) $set->unknown[$i]),
            $prefix . ': knowers ' . GroupPredictionModel::knowersKind($set, $i),
            $prefix . ': difficulty ' . $replay->source[$i],
            $prefix . ': event ' . ($set->competition[$i] ? 'yes' : 'no'),
        ];

        if (!$set->first[$i]) {
            $slices[] = 'repeats: own earlier time ' . ($ownEarlier[$i] ? 'yes' : 'no');
        }

        if ($replay->rough[$i] !== null) {
            $slices[] = $prefix . ': rough ' . ($replay->rough[$i] ? 'yes' : 'no');
        }

        return $slices;
    }

    /**
     * @param list<string> $groups
     * @return list<string>
     */
    private static function order(array $groups): array
    {
        $rank = static function (string $group): array {
            if ($group === 'all') {
                return [0, 0, $group];
            }

            if ($group === 'first tries' || $group === 'repeats') {
                return [$group === 'first tries' ? 1 : 3, 0, $group];
            }

            if (!str_contains($group, ': ')) {
                foreach (self::OVERALL_DIMENSIONS as $position => $name) {
                    if (str_starts_with($group, $name . ' ')) {
                        return [0, 1 + $position, $group];
                    }
                }
            }

            [$prefix, $slice] = explode(': ', $group, 2);
            $dimension = 99;

            foreach (self::DIMENSIONS as $position => $name) {
                if (str_starts_with($slice, $name . ' ')) {
                    $dimension = $position;

                    break;
                }
            }

            return [$prefix === 'first' ? 2 : 4, $dimension, $slice];
        };

        usort($groups, static fn (string $a, string $b): int => $rank($a) <=> $rank($b));

        return $groups;
    }

    /**
     * @param list<int> $rows
     * @return array<string, null|int|float>
     */
    private static function metrics(GroupResultSet $set, GroupReplay $replay, array $rows): array
    {
        $errors = [];
        $absolute = 0.0;
        $rule = 0.0;
        $hit50 = 0;
        $hit80 = 0;
        $windows = 0;
        $widths = [];
        $widths80 = [];
        $reference = 0.0;
        $modelOnReference = 0.0;
        $referenceRows = 0;
        $referenceHit50 = 0;
        $referenceHit80 = 0;
        $expected = 0.0;
        $expectedRows = 0;

        foreach ($rows as $i) {
            $y = log($set->seconds[$i]);
            $error = $y - (float) $replay->centre[$i];
            $errors[] = $error;
            $absolute += abs($error);
            $rule += abs($y - (float) $replay->base[$i]);
            $window = $replay->window[$i];

            if ($window !== null) {
                $windows++;
                $hit50 += $y >= $window[1] && $y <= $window[2] ? 1 : 0;
                $hit80 += $y >= $window[0] && $y <= $window[3] ? 1 : 0;
                $widths[] = exp($window[2] - $window[1]) - 1.0;
                $widths80[] = exp($window[3] - $window[0]) - 1.0;
            }

            if ($replay->expectedError[$i] !== null) {
                $expected += $replay->expectedError[$i];
                $expectedRows++;
            }

            $baselineCentre = $replay->baselineCentre[$i];
            $baselineWindow = $replay->baselineWindow[$i];

            if ($baselineCentre !== null) {
                $referenceRows++;
                $reference += abs($y - $baselineCentre);
                $modelOnReference += abs($error);

                if ($baselineWindow !== null) {
                    $referenceHit50 += $y >= $baselineWindow[1] && $y <= $baselineWindow[2] ? 1 : 0;
                    $referenceHit80 += $y >= $baselineWindow[0] && $y <= $baselineWindow[3] ? 1 : 0;
                }
            }
        }

        $n = count($rows);

        return [
            'rows' => $n,
            'error' => round($absolute / $n, 4),
            'bias' => round(GroupPredictionModel::median($errors), 4),
            'ruleError' => round($rule / $n, 4),
            'window50Hit' => $windows > 0 ? round($hit50 / $windows, 4) : null,
            'window80Hit' => $windows > 0 ? round($hit80 / $windows, 4) : null,
            'window50Width' => $widths !== [] ? round(GroupPredictionModel::median($widths), 4) : null,
            'window80Width' => $widths80 !== [] ? round(GroupPredictionModel::median($widths80), 4) : null,
            'expectedError' => $expectedRows > 0 ? round($expected / $expectedRows, 4) : null,
            'referenceRows' => $referenceRows,
            'referenceError' => $referenceRows > 0 ? round($reference / $referenceRows, 4) : null,
            'errorOnReferenceRows' => $referenceRows > 0 ? round($modelOnReference / $referenceRows, 4) : null,
            'referenceWindow50Hit' => $referenceRows > 0 ? round($referenceHit50 / $referenceRows, 4) : null,
            'referenceWindow80Hit' => $referenceRows > 0 ? round($referenceHit80 / $referenceRows, 4) : null,
        ];
    }

    /**
     * The variant's replay next to the stored live predictions on the same results.
     *
     * @param array<string, array{0: int, 1: int, 2: int, 3: int, 4: int}> $live
     * @param list<int> $rows
     * @return array<string, null|int|float>
     */
    private static function liveMetrics(GroupResultSet $set, GroupReplay $replay, array $live, array $rows): array
    {
        $stored = ['errors' => [], 'absolute' => 0.0, 'hit50' => 0, 'hit80' => 0, 'widths' => []];
        $replayed = ['errors' => [], 'absolute' => 0.0, 'hit50' => 0, 'hit80' => 0, 'widths' => []];

        foreach ($rows as $i) {
            $y = log($set->seconds[$i]);
            [$centre, $low50, $high50, $low80, $high80] = $live[$set->id[$i]];
            $error = $y - log($centre);
            $stored['errors'][] = $error;
            $stored['absolute'] += abs($error);
            $stored['hit50'] += $set->seconds[$i] >= $low50 && $set->seconds[$i] <= $high50 ? 1 : 0;
            $stored['hit80'] += $set->seconds[$i] >= $low80 && $set->seconds[$i] <= $high80 ? 1 : 0;
            $stored['widths'][] = $low50 > 0 ? $high50 / $low50 - 1.0 : 0.0;

            $error = $y - (float) $replay->centre[$i];
            $window = $replay->window[$i];
            $replayed['errors'][] = $error;
            $replayed['absolute'] += abs($error);

            if ($window !== null) {
                $replayed['hit50'] += $y >= $window[1] && $y <= $window[2] ? 1 : 0;
                $replayed['hit80'] += $y >= $window[0] && $y <= $window[3] ? 1 : 0;
                $replayed['widths'][] = exp($window[2] - $window[1]) - 1.0;
            }
        }

        $n = count($rows);

        return [
            'rows' => $n,
            'liveError' => round($stored['absolute'] / $n, 4),
            'liveBias' => round(GroupPredictionModel::median($stored['errors']), 4),
            'liveWindow50Hit' => round($stored['hit50'] / $n, 4),
            'liveWindow80Hit' => round($stored['hit80'] / $n, 4),
            'liveWindow50Width' => round(GroupPredictionModel::median($stored['widths']), 4),
            'error' => round($replayed['absolute'] / $n, 4),
            'bias' => round(GroupPredictionModel::median($replayed['errors']), 4),
            'window50Hit' => round($replayed['hit50'] / $n, 4),
            'window80Hit' => round($replayed['hit80'] / $n, 4),
            'window50Width' => $replayed['widths'] !== [] ? round(GroupPredictionModel::median($replayed['widths']), 4) : null,
        ];
    }

    /**
     * The synergy's reliability over every result (the whole history, as of each solve): per pair/team with at least
     * RELIABILITY_MINIMUM_RESULTS results, the mean residual against the coordination rule of its odd and of its even
     * results (in the order of the solves) - their correlation (raw and Spearman-Brown for the full length) and the
     * spread of the pairs'/teams' means.
     *
     * @return array<string, array<string, null|int|float>>
     */
    public static function reliability(GroupResultSet $set, GroupReplay $replay): array
    {
        $subsets = [
            'all results' => static fn (int $i): bool => true,
            'first tries' => static fn (int $i): bool => $set->first[$i],
            'pairs, 500 pieces, first tries, every member known' => static fn (int $i): bool => $set->first[$i] && $set->pieces[$i] === 500 && $set->members[$i] === 2 && $set->unknown[$i] === 0,
            'every member known' => static fn (int $i): bool => $set->unknown[$i] === 0,
            'with unknown members' => static fn (int $i): bool => $set->unknown[$i] > 0,
        ];
        $reliability = [];

        foreach ($subsets as $name => $belongs) {
            /** @var array<int, list<float>> $byTeam */
            $byTeam = [];

            for ($i = 0, $count = $set->count(); $i < $count; $i++) {
                $base = $replay->base[$i];

                if ($base !== null && $belongs($i)) {
                    $byTeam[$set->team[$i]][] = log($set->seconds[$i]) - $base;
                }
            }

            $odd = [];
            $even = [];
            $means = [];

            foreach ($byTeam as $residuals) {
                if (count($residuals) < self::RELIABILITY_MINIMUM_RESULTS) {
                    continue;
                }

                $oddSum = 0.0;
                $evenSum = 0.0;

                foreach ($residuals as $position => $residual) {
                    if ($position % 2 === 0) {
                        $oddSum += $residual;
                    } else {
                        $evenSum += $residual;
                    }
                }

                $odd[] = $oddSum / intdiv(count($residuals) + 1, 2);
                $even[] = $evenSum / intdiv(count($residuals), 2);
                $means[] = array_sum($residuals) / count($residuals);
            }

            $correlation = self::correlation($odd, $even);
            $reliability[$name] = [
                'teams' => count($means),
                'splitHalf' => $correlation !== null ? round($correlation, 4) : null,
                'spearmanBrown' => $correlation !== null ? round(2 * $correlation / (1 + $correlation), 4) : null,
                'sdOfTeamMeans' => count($means) >= 2 ? round(self::standardDeviation($means), 4) : null,
            ];
        }

        return $reliability;
    }

    /**
     * @param list<float> $a
     * @param list<float> $b
     */
    private static function correlation(array $a, array $b): null|float
    {
        $n = count($a);

        if ($n < 3) {
            return null;
        }

        $meanA = array_sum($a) / $n;
        $meanB = array_sum($b) / $n;
        $covariance = 0.0;
        $varianceA = 0.0;
        $varianceB = 0.0;

        for ($i = 0; $i < $n; $i++) {
            $covariance += ($a[$i] - $meanA) * ($b[$i] - $meanB);
            $varianceA += ($a[$i] - $meanA) ** 2;
            $varianceB += ($b[$i] - $meanB) ** 2;
        }

        return $varianceA > 0 && $varianceB > 0 ? $covariance / sqrt($varianceA * $varianceB) : null;
    }

    /**
     * @param list<float> $values
     */
    private static function standardDeviation(array $values): float
    {
        $mean = array_sum($values) / count($values);

        return sqrt(array_sum(array_map(static fn (float $value): float => ($value - $mean) ** 2, $values)) / count($values));
    }
}
