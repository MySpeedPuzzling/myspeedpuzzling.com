<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The candidate's v11 repeat (README "Candidate v11"): v10's repeat centre moved once more by a few explicit terms, each
 * with its own coefficient per gap group - v9 and v10 have one set for every gap, which averages a repeat of yesterday
 * with one after a year (docs/features/insights/ai-opportunities/10-gap-experiments.md E10, E11):
 *
 * log centre = log v10 + a_g + β_days,g × ln(1 + days since the last solve)
 *              + β_recent,g × recent + β_fast,g × min(recent - RECENT_KNEE, 0)
 *              + β_pace,g × (ln(statistical seconds per piece) - PACE_CENTRE)
 *              + β_close,g × close
 *
 * recent = the mean ln of the player's last 3 times on the puzzle (RecentPuzzleTimes) - log v10, clipped at ± RECENT_CLIP
 * (the knee: a centre slower than those times is pulled to them harder). close = max(0, ln(CLOSE_DAYS ÷ (1 + days between
 * the last two solves))): the last times came from practising in a row. After a long break (the 60+ day group) such times
 * say less about now, so both recent terms are weighted by 1 - close ÷ ln CLOSE_DAYS there (two solves on one day: not
 * at all, two weeks or more apart: fully).
 *
 * Fitted daily on v10's residuals (CandidateModelFitter::fitRepeatRefinement(), `repeat_refinement` in v7's JSON); the
 * window like v9's, around the moved centre.
 */
readonly final class RepeatRefinementModel
{
    public const string INTERCEPT = 'intercept';
    public const string DAYS = 'days';
    public const string RECENT = 'recent';
    public const string RECENT_FAST = 'recent_fast';
    public const string PACE = 'pace';
    public const string CLOSE = 'close';

    /** The terms in the design's order, each with the switch that keeps it (null = always) */
    public const array TERMS = [
        self::DAYS => null,
        self::RECENT => 'v11_recent',
        self::RECENT_FAST => 'v11_recent',
        self::PACE => 'v11_pace',
        self::CLOSE => 'v11_close',
    ];

    public const array GAP_GROUPS = ['lt30d', '30_59d', '60d'];
    public const float RECENT_CLIP = 0.4;
    public const float RECENT_KNEE = 0.08;
    public const float PACE_CENTRE = 1.9;
    public const float CLOSE_DAYS = 15.0;
    /** From this gap group on the recent times count less when they came close together */
    public const int LONG_BREAK_DAYS = 60;

    /**
     * @param array<string, array<string, float>> $coefficients by gap group, then term (INTERCEPT and TERMS' keys) - a
     *                                                          group or term without one adds nothing
     * @param list<float> $consistencyEdges the repeat spread's quartile edges (the window)
     * @param array<string, float> $gapTerms by gap bucket (RepeatSkillModel::GAP_BUCKETS, the first has none)
     * @param array<string, array{0: float, 1: float, 2: float, 3: float}> $quantiles by "x|…" key
     * @param array<string, int|float|string> $summary
     */
    public function __construct(
        public array $coefficients,
        public array $consistencyEdges,
        public float $spreadWeight = 0.0,
        public float $constant = 0.0,
        public array $gapTerms = [],
        public array $quantiles = [],
        public array $summary = [],
    ) {
    }

    public static function gapGroup(int $gapDays): string
    {
        return match (true) {
            $gapDays < 30 => 'lt30d',
            $gapDays < self::LONG_BREAK_DAYS => '30_59d',
            default => '60d',
        };
    }

    /**
     * The terms' values of a repeat (TERMS' keys) at $logCentre = ln of v10's centre.
     *
     * @return array<string, float>
     */
    public static function terms(RepeatRefinementInputs $inputs, float $logCentre): array
    {
        $recent = max(-self::RECENT_CLIP, min(self::RECENT_CLIP, $inputs->recentLog - $logCentre));
        $close = $inputs->previousGapDays !== null ? max(0.0, log(self::CLOSE_DAYS / (1.0 + max(0.0, $inputs->previousGapDays)))) : 0.0;
        $carried = $inputs->gapDays >= self::LONG_BREAK_DAYS ? 1.0 - $close / log(self::CLOSE_DAYS) : 1.0;

        return [
            self::DAYS => log(1.0 + max(0, $inputs->gapDays)),
            self::RECENT => $carried * $recent,
            self::RECENT_FAST => $carried * min($recent - self::RECENT_KNEE, 0.0),
            self::PACE => log(max(1, $inputs->statisticalSeconds) / max(1, $inputs->pieces)) - self::PACE_CENTRE,
            self::CLOSE => $close,
        ];
    }

    /**
     * The shift of v10's log centre.
     */
    public function shift(RepeatRefinementInputs $inputs, float $logCentre): float
    {
        $coefficients = $this->coefficients[self::gapGroup($inputs->gapDays)] ?? [];
        $shift = $coefficients[self::INTERCEPT] ?? 0.0;

        foreach (self::terms($inputs, $logCentre) as $term => $value) {
            $shift += ($coefficients[$term] ?? 0.0) * $value;
        }

        return $shift;
    }

    public function sigma(float $spread, string $gapBucket): float
    {
        $variance = $this->spreadWeight * $spread ** 2 + $this->constant + ($this->gapTerms[$gapBucket] ?? 0.0);

        return max(sqrt(max($variance, 0.0)), PredictionModelParameters::MINIMUM_SIGMA);
    }

    /**
     * @param list<string> $keys from the most specific
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    public function quantilesFor(array $keys): array
    {
        foreach ($keys as $key) {
            if (isset($this->quantiles[$key])) {
                return $this->quantiles[$key];
            }
        }

        return CandidateModelParameters::RESEARCH_QUANTILES;
    }

    /**
     * @param array<string, float> $gapTerms
     * @param array<string, array{0: float, 1: float, 2: float, 3: float}> $quantiles
     * @param array<string, int|float|string> $summary
     */
    public function withWindow(float $spreadWeight, float $constant, array $gapTerms, array $quantiles, array $summary = []): self
    {
        return new self($this->coefficients, $this->consistencyEdges, $spreadWeight, $constant, $gapTerms, $quantiles, [...$this->summary, ...$summary]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'coefficients' => $this->coefficients,
            'consistency_edges' => $this->consistencyEdges,
            'spread_weight' => $this->spreadWeight,
            'constant' => $this->constant,
            'gap_terms' => $this->gapTerms,
            'quantiles' => $this->quantiles,
            'summary' => $this->summary,
        ];
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): null|self
    {
        $coefficients = [];

        foreach (is_array($data['coefficients'] ?? null) ? $data['coefficients'] : [] as $group => $terms) {
            if (is_string($group) && in_array($group, self::GAP_GROUPS, true) && self::floats($terms) !== []) {
                $coefficients[$group] = self::floats($terms);
            }
        }

        if ($coefficients === []) {
            return null;
        }

        $edges = [];

        foreach (is_array($data['consistency_edges'] ?? null) ? $data['consistency_edges'] : [] as $edge) {
            if (is_numeric($edge)) {
                $edges[] = (float) $edge;
            }
        }

        $quantiles = [];

        foreach (is_array($data['quantiles'] ?? null) ? $data['quantiles'] : [] as $key => $values) {
            if (is_string($key) && is_array($values) && count($values) === 4) {
                $values = array_map(static fn (mixed $value): float => is_numeric($value) ? (float) $value : 0.0, array_values($values));
                $quantiles[$key] = [$values[0], $values[1], $values[2], $values[3]];
            }
        }

        $summary = [];

        foreach (is_array($data['summary'] ?? null) ? $data['summary'] : [] as $key => $value) {
            if (is_string($key) && (is_int($value) || is_float($value) || is_string($value))) {
                $summary[$key] = $value;
            }
        }

        return new self(
            $coefficients,
            count($edges) === 3 ? $edges : CandidateModelParameters::defaults()->repeatConsistencyEdges,
            is_numeric($data['spread_weight'] ?? null) ? (float) $data['spread_weight'] : 0.0,
            is_numeric($data['constant'] ?? null) ? (float) $data['constant'] : 0.0,
            self::floats($data['gap_terms'] ?? null),
            $quantiles,
            $summary,
        );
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
