<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The candidate's v9 repeat (README "Candidate v9"): v8's repeat centre (RepeatSkillModel) moved by a correction of
 * explicit, explainable terms - what the residual lab (docs/features/insights/ai-opportunities/09-out-of-the-box.md
 * §4b-4c) found v8's repeats still miss:
 *
 * log centre = log v8 + a
 *              + β_attempts × ln(1 + the player's earlier solves of the puzzle)
 *              + β_days × ln(1 + days since the last of them)        (on top of v8's own gap term)
 *              + β_solo × ln(1 + the player's earlier solo solves) + β_group × ln(1 + their earlier pair / team results)
 *              + the offset of v8's window bucket (x|c…|size|g…, shrunk toward 0)
 *              + the offset of the puzzle's brand (shrunk toward 0, κ chosen by the fit)
 *
 * Every input as of the solve (RepeatCorrectionInputs). Fitted daily inside the candidate's fit
 * (CandidateModelFitter::fitRepeatCorrection(), `repeat_correction` in v7's JSON) on v8's residuals: a Huber fit
 * (δ 0.15) of the continuous terms, recency-weighted (half-life RECENCY_HALF_LIFE_DAYS), backfitted with the two offset
 * sets. Each part behind a CandidateFeatures switch (v9_attempts, v9_days, v9_volume, v9_bucket, v9_brand, v9_recency) -
 * a switched-off part has no coefficient, so it adds nothing. The window: σ² by non-negative least squares around the
 * moved centre and the standardised errors' quantiles by v8's keys, like v8's.
 *
 * Long gaps fade to v8 (fadeFor()): the whole correction × 1 up to FADE_FROM_DAYS since the last attempt, falling
 * linearly to 0 at FADE_TO_DAYS - beyond that a repeat is v8's. The continuous terms extrapolate there (few repeats,
 * days and volume terms at their largest) and v8 is already slightly slow on them: measured on the copy of production
 * (2026-12-12, cuts 09-01 / 10-01), 2 years+ went from +0.7 % / +3.2 % against v8 to exactly v8, 1-2 years -0.2 % /
 * -0.5 % (was 0.0 / -0.3), every repeat -1.5 % / -1.4 % (was -1.5 / -1.2); capping only the days term at a year did
 * not help (+0.6 % / +2.9 %).
 *
 * First tries are untouched: v9's first try is v7's (labelled 7).
 */
readonly final class RepeatCorrectionModel
{
    public const string INTERCEPT = 'intercept';
    public const string ATTEMPTS = 'attempts';
    public const string DAYS = 'days';
    public const string SOLO = 'solo';
    public const string GROUP = 'group';
    public const string FORGETTING = 'forgetting';
    public const string PRACTICE = 'practice';
    public const string BIAS = 'bias';
    public const string LONG = 'long';

    /** The continuous terms in the design's order, each with the switch that keeps it */
    public const array TERMS = [
        self::ATTEMPTS => 'v9_attempts',
        self::DAYS => 'v9_days',
        self::SOLO => 'v9_volume',
        self::GROUP => 'v9_volume',
        self::FORGETTING => 'v10_forgetting',
        self::PRACTICE => 'v10_practice',
        self::BIAS => 'v10_bias',
        self::LONG => 'v10_long',
    ];

    /** Recent repeats weigh more in the fit (switch v9_recency): weight = 2^(-age ÷ half-life), age before the fit's end */
    public const float RECENCY_HALF_LIFE_DAYS = 120.0;
    /** The correction is whole up to this gap since the last attempt ... */
    public const int FADE_FROM_DAYS = 365;
    /** ... and gone from this gap on (fadeFor()) */
    public const int FADE_TO_DAYS = 730;

    /**
     * @param array<string, float> $coefficients by term (INTERCEPT and TERMS' keys) - a missing term adds nothing
     * @param array<string, float> $bucketOffsets by v8's most specific window key (RepeatSkillModel::keys()[0])
     * @param array<string, float> $brandOffsets by brand id
     * @param list<float> $consistencyEdges the repeat spread's quartile edges (the bucket keys and the window)
     * @param array<string, float> $gapTerms by gap bucket (RepeatSkillModel::GAP_BUCKETS, the first has none)
     * @param array<string, array{0: float, 1: float, 2: float, 3: float}> $quantiles by "x|…" key
     * @param array<string, int|float|string> $summary
     */
    public function __construct(
        public array $coefficients,
        public array $bucketOffsets,
        public array $brandOffsets,
        public array $consistencyEdges,
        public float $spreadWeight = 0.0,
        public float $constant = 0.0,
        public array $gapTerms = [],
        public array $quantiles = [],
        public array $summary = [],
    ) {
    }

    /**
     * The continuous terms' values of a repeat (TERMS' keys).
     *
     * @return array<string, float>
     */
    public static function terms(RepeatCorrectionInputs $inputs): array
    {
        return [
            self::ATTEMPTS => log(1.0 + max(0, $inputs->previousSolves)),
            self::DAYS => log(1.0 + max(0, $inputs->gapDays)),
            self::SOLO => log(1.0 + max(0, $inputs->soloSolves)),
            self::GROUP => log(1.0 + max(0, $inputs->groupSolves)),
            self::FORGETTING => $inputs->forgetting * log(1.0 + max(0, $inputs->gapDays) / 30.0),
            self::PRACTICE => log(1.0 + max(0, $inputs->practice)) * log(1.0 + max(0, $inputs->gapDays) / 30.0),
            self::BIAS => $inputs->bias,
            self::LONG => $inputs->longMiss * log(1.0 + max(0, $inputs->gapDays) / 30.0),
        ];
    }

    /**
     * v8's most specific window key of the repeat - its bucket offset's key.
     *
     * @param list<float> $consistencyEdges
     */
    public static function bucketKey(RepeatCorrectionInputs $inputs, array $consistencyEdges): string
    {
        return RepeatSkillModel::keys(WindowBucket::quartile($inputs->spread, $consistencyEdges), $inputs->group, RepeatSkillModel::gapBucket($inputs->gapDays))[0];
    }

    /**
     * The shift of v8's log centre.
     */
    public function shift(RepeatCorrectionInputs $inputs): float
    {
        $shift = $this->coefficients[self::INTERCEPT] ?? 0.0;

        foreach (self::terms($inputs) as $term => $value) {
            $shift += ($this->coefficients[$term] ?? 0.0) * $value;
        }

        $shift += $this->bucketOffsets[self::bucketKey($inputs, $this->consistencyEdges)] ?? 0.0;

        if ($inputs->brandId !== null) {
            $shift += $this->brandOffsets[$inputs->brandId] ?? 0.0;
        }

        return $shift * self::fadeFor($inputs->gapDays);
    }

    /**
     * How much of the correction a repeat gets by the days since its last attempt: 1 up to FADE_FROM_DAYS, 0 from
     * FADE_TO_DAYS on (v8's repeat), linear between.
     */
    public static function fadeFor(int $gapDays): float
    {
        return max(0.0, min(1.0, (self::FADE_TO_DAYS - $gapDays) / (self::FADE_TO_DAYS - self::FADE_FROM_DAYS)));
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
        return new self($this->coefficients, $this->bucketOffsets, $this->brandOffsets, $this->consistencyEdges, $spreadWeight, $constant, $gapTerms, $quantiles, [...$this->summary, ...$summary]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'coefficients' => $this->coefficients,
            'bucket_offsets' => $this->bucketOffsets,
            'brand_offsets' => $this->brandOffsets,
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
        $coefficients = self::floats($data['coefficients'] ?? null);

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
            self::floats($data['bucket_offsets'] ?? null),
            self::floats($data['brand_offsets'] ?? null),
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
