<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\TimePredictionResult;

/**
 * v12's fit for one kind of solve - a first try (on v7's prediction) or a repeat (on v11's):
 *
 * log centre = log base + a + own × (β_own under 60 days since the last solve of the puzzle, β_own_long from then on)
 *              + β_away × away                                                             (repeats only)
 * each end of the two ranges = the base's distance from its centre × f × its calibration constant
 * f = e^(θ0 + θ_record × record + θ_size × size record + θ_away × away + θ_return × returning), within WIDTH_MIN - WIDTH_MAX -
 * and so is f × its constant: the calibration never takes an end past the bounds
 *
 * The guard comes last, after the calibration: a first try on an unusual puzzle (solved by fewer than GUARD_SOLVERS, or a
 * difficulty from GUARD_DIFFICULTY up) never gets a range narrower than the base's, however close the player's record is.
 */
readonly final class OwnRecordPart
{
    public const float WIDTH_MIN = 0.6;
    public const float WIDTH_MAX = 1.8;
    public const int GUARD_SOLVERS = 5;
    public const float GUARD_DIFFICULTY = 1.25;
    public const int LONG_GAP_DAYS = 60;
    /** A fit whose calibration constants leave these is not stored (problem()): every one measured was 0.95 - 1.05 */
    public const float CALIBRATION_MIN = 0.8;
    public const float CALIBRATION_MAX = 1.25;

    /** The centre's and the width's terms in their fitted order, each with the switch that keeps it */
    public const array CENTRE_TERMS = ['own' => 'v12_own', 'own_long' => 'v12_own', 'away' => 'v12_away'];
    public const array WIDTH_TERMS = ['record' => 'v12_record', 'size_record' => 'v12_record', 'away' => 'v12_away_width', 'returning' => 'v12_away_width'];

    /**
     * @param array<string, float> $centre intercept and CENTRE_TERMS - empty = the base's centre
     * @param array<string, float> $width intercept and WIDTH_TERMS
     * @param array{0: float, 1: float, 2: float, 3: float} $calibration of the 10 / 25 / 75 / 90 % ends
     * @param bool $converged whether the fit that has just made it came to rest - not stored: only a sound fit is
     */
    public function __construct(
        public array $centre,
        public array $width,
        public array $calibration,
        public bool $converged = true,
    ) {
    }

    /**
     * Why this fit must not replace the last one; null = it is sound
     */
    public function problem(): null|string
    {
        if ($this->converged === false) {
            return 'the width did not converge';
        }

        foreach ($this->calibration as $constant) {
            // Written so that NAN is a problem too
            if (($constant >= self::CALIBRATION_MIN && $constant <= self::CALIBRATION_MAX) === false) {
                return sprintf('calibration %.3f outside %.2f - %.2f', $constant, self::CALIBRATION_MIN, self::CALIBRATION_MAX);
            }
        }

        return null;
    }

    /**
     * @return array<string, float>
     */
    public static function centreTerms(OwnRecordInputs $inputs, int $gapDays): array
    {
        return [
            'own' => $gapDays < self::LONG_GAP_DAYS ? $inputs->own : 0.0,
            'own_long' => $gapDays >= self::LONG_GAP_DAYS ? $inputs->own : 0.0,
            'away' => $inputs->away,
        ];
    }

    /**
     * @return array<string, float>
     */
    public static function widthTerms(OwnRecordInputs $inputs): array
    {
        return ['record' => $inputs->record, 'size_record' => $inputs->sizeRecord, 'away' => $inputs->away, 'returning' => $inputs->returning];
    }

    public function shift(OwnRecordInputs $inputs, int $gapDays): float
    {
        return self::sum($this->centre, self::centreTerms($inputs, $gapDays));
    }

    public function factor(OwnRecordInputs $inputs): float
    {
        return max(self::WIDTH_MIN, min(self::WIDTH_MAX, exp(self::sum($this->width, self::widthTerms($inputs)))));
    }

    public static function isUnusual(null|int $solvers, null|float $difficulty): bool
    {
        return ($solvers ?? 0) < self::GUARD_SOLVERS || ($difficulty ?? 1.0) >= self::GUARD_DIFFICULTY;
    }

    /**
     * The prediction moved: its centre by the shift, its ranges around it by the factor.
     *
     * @param null|int $gapDays days since the player's last solve of the puzzle - null = a first try (its centre stays)
     */
    public function apply(TimePredictionResult $base, OwnRecordInputs $inputs, null|int $gapDays): TimePredictionResult
    {
        $shift = $gapDays !== null ? $this->shift($inputs, $gapDays) : 0.0;
        $centre = $base->predictedSeconds * exp($shift);
        $factor = $this->factor($inputs);
        $guarded = $gapDays === null && self::isUnusual($base->kIndices, $base->difficultyForPlayer > 0.0 ? $base->difficultyForPlayer : null);
        $ends = [];

        foreach ([$base->range80LowSeconds, $base->rangeLowSeconds, $base->rangeHighSeconds, $base->range80HighSeconds] as $index => $end) {
            $multiplier = max(self::WIDTH_MIN, min(self::WIDTH_MAX, $factor * $this->calibration[$index]));
            $ends[] = $end !== null && $end > 0 ? $centre * ($end / $base->predictedSeconds) ** ($guarded ? max(1.0, $multiplier) : $multiplier) : null;
        }

        [$low80, $low50, $high50, $high80] = $ends;
        $low50 = min($low50 ?? $centre, $centre);
        $high50 = max($high50 ?? $centre, $centre);

        return $base->withCentreAndRanges(
            max(1, (int) round($centre)),
            max(1, (int) round($low50)),
            max(1, (int) round($high50)),
            $low80 !== null ? max(1, (int) round(min($low80, $low50))) : null,
            $high80 !== null ? max(1, (int) round(max($high80, $high50))) : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['centre' => $this->centre, 'width' => $this->width, 'calibration' => $this->calibration];
    }

    /**
     * Null when anything the calculation needs is missing or no number - the model is all or nothing
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): null|self
    {
        $calibration = is_array($data['calibration'] ?? null) ? array_values($data['calibration']) : [];

        if (count($calibration) !== 4 || !is_array($data['width'] ?? null) || $data['width'] === []) {
            return null;
        }

        $numbers = [];

        foreach ($calibration as $value) {
            if (!is_numeric($value)) {
                return null;
            }

            $numbers[] = (float) $value;
        }

        return new self(self::floats($data['centre'] ?? null), self::floats($data['width']), [$numbers[0], $numbers[1], $numbers[2], $numbers[3]]);
    }

    /**
     * @param array<string, float> $coefficients
     * @param array<string, float> $terms
     */
    private static function sum(array $coefficients, array $terms): float
    {
        $sum = $coefficients['intercept'] ?? 0.0;

        foreach ($terms as $term => $value) {
            $sum += ($coefficients[$term] ?? 0.0) * $value;
        }

        return $sum;
    }

    /**
     * @return array<string, float>
     */
    private static function floats(mixed $value): array
    {
        $floats = [];

        foreach (is_array($value) ? $value : [] as $key => $number) {
            if (is_string($key) && is_numeric($number)) {
                $floats[$key] = (float) $number;
            }
        }

        return $floats;
    }
}
