<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The candidate's v8 repeat (README "Candidate v8"): the statistical repeat centre (the player's earlier times, Holt)
 * pulled toward what the candidate would predict for a first try of the puzzle today, with a weight that grows with the
 * time since the last solve - a fresh repeat leans on the earlier times, an old one on the player's current pace and the
 * puzzle's difficulty. That one term covers both effects of a long gap: a player who got much faster since (the earlier
 * times are a stale anchor) and one who did not (they forgot the puzzle - the current first-try view is slower than
 * the earlier times, and the gap offset of v7 averaged the two away).
 *
 * log centre = log Holt + c0 + c1 × g + clamp(b0 + b1 × g, 0, 1) × clip(log first try - log Holt, ± DIFFERENCE_CLIP)
 * with g = ln(1 + days since the last solve ÷ 30), one set of coefficients per attempt group (the first repeat - its
 * centre is one earlier time - and later ones), fitted daily by a robust (Huber) regression of the window's repeats.
 * A repeat without a first-try view keeps v7's repeat (CandidatePredictionCalculator::skillRepeat()).
 *
 * The window: σ² = spread weight × the player's repeat spread² + constant + a term per gap bucket (non-negative least
 * squares on the squared errors around this centre), then the quantiles of the standardised errors by consistency
 * quartile × size group × gap bucket ("x|…" keys, the most specific with enough samples).
 */
readonly final class RepeatSkillModel
{
    public const string FIRST = 'first';
    public const string LATER = 'later';
    public const float DIFFERENCE_CLIP = 0.7;
    public const array GAP_BUCKETS = ['lt30d', '1_3m', '3_12m', '1_2y', 'gt2y'];

    /**
     * @param array<string, array{0: float, 1: float, 2: float, 3: float}> $coefficients by attempt group: c0, c1, b0, b1
     * @param array<string, float> $gapTerms by gap bucket (GAP_BUCKETS, the first has none)
     * @param list<float> $consistencyEdges the repeat spread's quartile edges
     * @param array<string, array{0: float, 1: float, 2: float, 3: float}> $quantiles by "x|…" key
     * @param array<string, int|float|string> $summary
     */
    public function __construct(
        public array $coefficients,
        public float $spreadWeight,
        public float $constant,
        public array $gapTerms,
        public array $consistencyEdges,
        public array $quantiles,
        public array $summary = [],
    ) {
    }

    /**
     * The gap bucket of v8's window - v7's (TimePredictionCalculator::classifyGap()) with the last split in two.
     */
    public static function gapBucket(int $gapDays): string
    {
        return match (true) {
            $gapDays < 30 => 'lt30d',
            $gapDays < 90 => '1_3m',
            $gapDays < 365 => '3_12m',
            $gapDays < 730 => '1_2y',
            default => 'gt2y',
        };
    }

    public static function attemptGroup(int $previousSolves): string
    {
        return $previousSolves <= 1 ? self::FIRST : self::LATER;
    }

    public static function gapFeature(int $gapDays): float
    {
        return log(1.0 + max(0, $gapDays) / 30.0);
    }

    /**
     * The clipped difference the weight multiplies: log first try - log centre.
     */
    public static function difference(float $logFirstTry, float $logCentre): float
    {
        return max(-self::DIFFERENCE_CLIP, min(self::DIFFERENCE_CLIP, $logFirstTry - $logCentre));
    }

    /**
     * The shift of the log centre - null for an attempt group the fit had no coefficients for.
     */
    public function shift(float $difference, int $gapDays, int $previousSolves): null|float
    {
        $coefficients = $this->coefficients[self::attemptGroup($previousSolves)] ?? null;

        if ($coefficients === null) {
            return null;
        }

        $g = self::gapFeature($gapDays);

        return $coefficients[0] + $coefficients[1] * $g + $this->weight($gapDays, $previousSolves) * $difference;
    }

    /**
     * How far the centre moves toward the first-try view (0 = Holt alone, 1 = the first-try view alone).
     */
    public function weight(int $gapDays, int $previousSolves): float
    {
        $coefficients = $this->coefficients[self::attemptGroup($previousSolves)] ?? null;

        if ($coefficients === null) {
            return 0.0;
        }

        return max(0.0, min(1.0, $coefficients[2] + $coefficients[3] * self::gapFeature($gapDays)));
    }

    public function sigma(float $spread, string $gapBucket): float
    {
        $variance = $this->spreadWeight * $spread ** 2 + $this->constant + ($this->gapTerms[$gapBucket] ?? 0.0);

        return max(sqrt(max($variance, 0.0)), PredictionModelParameters::MINIMUM_SIGMA);
    }

    /**
     * @return list<string> from the most specific
     */
    public static function keys(int $consistency, PiecesGroup $group, string $gapBucket): array
    {
        return [
            sprintf('x|c%d|%s|g%s', $consistency, $group->value, $gapBucket),
            sprintf('x|c%d|g%s', $consistency, $gapBucket),
            sprintf('x|g%s', $gapBucket),
            'x',
        ];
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
     * @param list<float> $consistencyEdges
     * @param array<string, array{0: float, 1: float, 2: float, 3: float}> $quantiles
     * @param array<string, int|float|string> $summary
     */
    public function withWindow(float $spreadWeight, float $constant, array $gapTerms, array $consistencyEdges, array $quantiles, array $summary): self
    {
        return new self($this->coefficients, $spreadWeight, $constant, $gapTerms, $consistencyEdges, $quantiles, [...$this->summary, ...$summary]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'coefficients' => $this->coefficients,
            'spread_weight' => $this->spreadWeight,
            'constant' => $this->constant,
            'gap_terms' => $this->gapTerms,
            'consistency_edges' => $this->consistencyEdges,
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

        foreach (is_array($data['coefficients'] ?? null) ? $data['coefficients'] : [] as $group => $values) {
            if (($group === self::FIRST || $group === self::LATER) && is_array($values) && count($values) === 4) {
                $values = array_map(static fn (mixed $value): float => is_numeric($value) ? (float) $value : 0.0, array_values($values));
                $coefficients[$group] = [$values[0], $values[1], $values[2], $values[3]];
            }
        }

        if ($coefficients === []) {
            return null;
        }

        $gapTerms = [];

        foreach (is_array($data['gap_terms'] ?? null) ? $data['gap_terms'] : [] as $gap => $term) {
            if (is_string($gap) && is_numeric($term)) {
                $gapTerms[$gap] = (float) $term;
            }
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
            is_numeric($data['spread_weight'] ?? null) ? (float) $data['spread_weight'] : 0.0,
            is_numeric($data['constant'] ?? null) ? (float) $data['constant'] : 0.0,
            $gapTerms,
            count($edges) === 3 ? $edges : CandidateModelParameters::defaults()->repeatConsistencyEdges,
            $quantiles,
            $summary,
        );
    }
}
