<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChange;

/**
 * The candidate's v13 (README "Candidate v13"): v12's repeat moved by how the player's times usually change. One set of
 * coefficients per gap group (UsualChange::GROUPS):
 *
 * ln centre = ln v12 + a + β · (unknown, faster, slower, own slope, v12 against v7)
 *
 * The ranges move with the centre. Fitted daily on the stored predictions (UsualChangeFitter), stored as the
 * prediction_model_fit row of version 13.
 */
readonly final class UsualChangeModel
{
    public const array TERMS = ['intercept', 'unknown', 'faster', 'slower', 'own_slope', 'v12_to_v7'];
    /** No time moves further than this (a quarter, as a log) */
    public const float LARGEST_SHIFT = 0.25;
    /** What a sound fit stays within: every coefficient measured was -0.1 - 1.1, every intercept within 0.005 (problem()) */
    private const float LARGEST_COEFFICIENT = 2.0;
    private const float LARGEST_INTERCEPT = 0.03;

    /**
     * @param list<float> $usual the usual change (a log) per kind of repeat, UsualChange::kind()
     * @param array<string, array<string, float>> $coefficients gap group => term => coefficient
     */
    public function __construct(
        public array $usual,
        public array $coefficients,
    ) {
    }

    /**
     * Why this fit must not replace the last one; null = it is sound
     */
    public function problem(): null|string
    {
        foreach ($this->usual as $kind => $change) {
            // Written so that NAN is a problem too
            if ((abs($change) <= 0.5) === false) {
                return sprintf('usual change %.3f of kind %d', $change, $kind);
            }
        }

        foreach ($this->coefficients as $group => $coefficients) {
            foreach ($coefficients as $term => $value) {
                if ((abs($value) <= ($term === 'intercept' ? self::LARGEST_INTERCEPT : self::LARGEST_COEFFICIENT)) === false) {
                    return sprintf('%s: %s %.3f', $group, $term, $value);
                }
            }
        }

        return null;
    }

    /**
     * @param list<PastRepeat> $known the player's known repeats of the same length of gap, newest first
     */
    public function apply(TimePredictionResult $v12, int $v7Seconds, LastSolve $last, array $known): TimePredictionResult
    {
        $kind = UsualChange::kind($last->gapDays, $last->solves);
        $terms = UsualChange::terms($known, $kind, log($v12->predictedSeconds / $last->seconds), log($v12->predictedSeconds / $v7Seconds), $this->usual);
        $shift = 0.0;

        foreach (self::TERMS as $index => $term) {
            $shift += ($this->coefficients[UsualChange::group($kind)][$term] ?? 0.0) * ($terms[$index] ?? 0.0);
        }

        $factor = exp(max(-self::LARGEST_SHIFT, min(self::LARGEST_SHIFT, $shift)));
        $moved = static fn (int $seconds): int => max(1, (int) round($seconds * $factor));

        return $v12->withCentreAndRanges(
            $moved($v12->predictedSeconds),
            $moved($v12->rangeLowSeconds),
            $moved($v12->rangeHighSeconds),
            $v12->range80LowSeconds !== null ? $moved($v12->range80LowSeconds) : null,
            $v12->range80HighSeconds !== null ? $moved($v12->range80HighSeconds) : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['usual' => $this->usual, 'coefficients' => $this->coefficients];
    }

    /**
     * Null when anything the calculation needs is missing or no number - the model is all or nothing
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): null|self
    {
        $usual = [];

        foreach (is_array($data['usual'] ?? null) ? $data['usual'] : [] as $change) {
            if (!is_numeric($change)) {
                return null;
            }

            $usual[] = (float) $change;
        }

        $coefficients = [];

        foreach (UsualChange::GROUPS as $group) {
            foreach (self::TERMS as $term) {
                $stored = is_array($data['coefficients'] ?? null) ? $data['coefficients'][$group] ?? null : null;
                $value = is_array($stored) ? $stored[$term] ?? null : null;

                if (!is_numeric($value)) {
                    return null;
                }

                $coefficients[$group][$term] = (float) $value;
            }
        }

        return count($usual) === UsualChange::KINDS ? new self($usual, $coefficients) : null;
    }
}
