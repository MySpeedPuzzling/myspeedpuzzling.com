<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The fitted pair/team model (docs/features/puzzle-intelligence/README.md "Pair and team predictions",
 * Group\GroupPredictionModel), stored as JSON in group_prediction_fit. Every number is in log seconds / log units.
 *
 * - coordination: log c per "size|first|unknown" (size 2 / 3 / 4 = four or more, first 1 / 0, unknown members 0 / 1 / 2 = two or more)
 * - kappaKnown / kappaUnknown: the synergy's pseudo-count (a pair/team without / with unknown members)
 * - halfLifeDays: how fast a pair/team's earlier results fade from its synergy (null = never)
 * - memberKappa: the pseudo-count of a member's offset over all their pairs/teams - the synergy's prior
 * - experienceOffsets / sourceOffsets: shrunk centre offsets per the pair/team's earlier results and the difficulty's source
 * - repeatLogRatio: a repeat after the same pair/team's own earlier time on the puzzle = that time × e^ratio
 * - scaleFactors / quantiles: the window - the residual's scale per factor level (kind, difficulty source, unknown
 *   members, experience, size) and the quantiles (10, 25, 75, 90 %) of the scaled residual per kind
 * - baselineCoordination / baselineQuantiles: the reference (the coordination rule, "size|first"; quantiles per size)
 *
 * Model v2 (docs/features/pair-team-predictions/README.md "Model v2"), each part switchable like v1's:
 * - coordination keys "size|knowers|unknown" (H1 size 2-6 = six or more, H2 knowers n / s / a = none / some / all
 *   members solved the puzzle before) and coordinationCurve: ln c = a + b ln size per "knowers|unknown" for a thin bucket
 * - puzzleKappa: the "splits well" puzzle offset's pseudo-count (H3)
 * - calibration: the window scale's out-of-period factor per slice level (H5, killed - evaluation.md);
 *   scaleBands: the edges of the scale's terciles - with H5's window levels the quantiles (and meanAbsoluteZ) are per
 *   "kind|band" (low / mid / high); meanAbsoluteZ: the mean |scaled residual| per kind (and band) - the expected error
 *   of a prediction = it × its scale (the "rough" flag)
 * A fit of version 1 has every v2 part off whatever its `off` says (isOn()).
 *
 * Model v3 (docs/features/pair-team-predictions/README.md "Model v3"): v2's parameters (the same base, refitted the same
 * way) plus `correction` (GroupCorrection - explicit terms on v2's residuals, null = v3 is v2) and, with the part
 * corr_windows, the window's scale factors and quantiles re-fitted around the corrected centre. A fit of version 1 or 2
 * has every v3 part off and no correction.
 */
readonly final class GroupModelParameters
{
    /** The parts an evaluation can switch off one at a time (`evaluate-group-predictions --off=`) */
    public const string PART_SYNERGY = 'synergy';
    public const string PART_DRIFT = 'drift';
    public const string PART_MEMBER = 'member';
    public const string PART_DECAY = 'decay';
    public const string PART_OFFSETS = 'offsets';
    public const string PART_OWN_REPEAT = 'own_repeat';
    public const string PART_EVENT = 'event';

    /** Model v2: H1 c per actual size 2, 3, 4, 5, 6+ */
    public const string PART_SIZES = 'sizes';
    /** Model v2: H2 the share of members who solved the puzzle before, instead of the first-try flag */
    public const string PART_KNOWERS = 'knowers';
    /** Model v2: H3 the per-puzzle "splits well" offset */
    public const string PART_PUZZLE = 'puzzle';
    /** Model v2: H5 the window's kind × experience level and size 5+ */
    public const string PART_WINDOW_LEVELS = 'window_levels';
    /** Model v2: H5 the window scale's out-of-period calibration per slice */
    public const string PART_CALIBRATION = 'calibration';

    /** The parts version 2 added - always off in a version 1 fit */
    public const array V2_PARTS = [self::PART_SIZES, self::PART_KNOWERS, self::PART_PUZZLE, self::PART_WINDOW_LEVELS, self::PART_CALIBRATION];

    /** Model v3 (GroupCorrection, README "Model v3"): the correction's term groups ... */
    public const string PART_CORRECTION_PUZZLE = 'corr_puzzle';
    public const string PART_CORRECTION_VOLUME = 'corr_volume';
    public const string PART_CORRECTION_SITUATION = 'corr_situation';
    public const string PART_CORRECTION_TEAM = 'corr_team';
    public const string PART_CORRECTION_GUESTS = 'corr_guests';
    public const string PART_CORRECTION_HISTORY = 'corr_history';
    public const string PART_CORRECTION_INTERACTIONS = 'corr_interactions';
    public const string PART_CORRECTION_UNRATED = 'corr_unrated';
    /** ... the shrunk offset per brand × size class ... */
    public const string PART_CORRECTION_BRAND = 'corr_brand';
    /** ... and the windows re-fitted around the corrected centre (off = v2's scale and quantiles around it) */
    public const string PART_CORRECTION_WINDOWS = 'corr_windows';

    /** v3's terms (GroupCorrection::TERMS' parts) */
    public const array V3_TERM_PARTS = [self::PART_CORRECTION_PUZZLE, self::PART_CORRECTION_VOLUME, self::PART_CORRECTION_SITUATION, self::PART_CORRECTION_TEAM, self::PART_CORRECTION_GUESTS, self::PART_CORRECTION_HISTORY, self::PART_CORRECTION_INTERACTIONS, self::PART_CORRECTION_UNRATED];

    /** The parts version 3 added - always off in a version 1 or 2 fit */
    public const array V3_PARTS = [...self::V3_TERM_PARTS, self::PART_CORRECTION_BRAND, self::PART_CORRECTION_WINDOWS];

    public const array PARTS = [self::PART_SYNERGY, self::PART_DRIFT, self::PART_MEMBER, self::PART_DECAY, self::PART_OFFSETS, self::PART_OWN_REPEAT, self::PART_EVENT, ...self::V2_PARTS, ...self::V3_PARTS];

    /**
     * @param list<string> $off
     * @param array<int|string, float> $coordination
     * @param array<int|string, float> $experienceOffsets
     * @param array<int|string, float> $sourceOffsets
     * @param array<int|string, float> $eventOffsets
     * @param array<int|string, float> $scaleFactors
     * @param array<int|string, list<float>> $quantiles
     * @param array<int|string, float> $baselineCoordination
     * @param array<int|string, list<float>> $baselineQuantiles
     * @param array<string, int|float|string> $summary
     * @param array<int|string, list<float>> $coordinationCurve "knowers|unknown" => [a, b]
     * @param array<int|string, float> $calibration
     * @param array<int|string, float> $meanAbsoluteZ
     * @param list<float> $scaleBands
     */
    public function __construct(
        public int $modelVersion,
        public float $tau,
        public array $off,
        public array $coordination,
        public float $kappaKnown,
        public float $kappaUnknown,
        public null|float $halfLifeDays,
        public float $memberKappa,
        public array $experienceOffsets,
        public array $sourceOffsets,
        public array $eventOffsets,
        public float $repeatLogRatio,
        public array $scaleFactors,
        public array $quantiles,
        public array $baselineCoordination,
        public array $baselineQuantiles,
        public array $summary = [],
        public float $puzzleKappa = 20.0,
        public array $coordinationCurve = [],
        public array $calibration = [],
        public array $meanAbsoluteZ = [],
        public array $scaleBands = [],
        public null|GroupCorrection $correction = null,
    ) {
    }

    public function isOn(string $part): bool
    {
        if ($this->modelVersion < 2 && in_array($part, self::V2_PARTS, true)) {
            return false;
        }

        if ($this->modelVersion < 3 && in_array($part, self::V3_PARTS, true)) {
            return false;
        }

        return !in_array($part, $this->off, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'model_version' => $this->modelVersion,
            'tau' => $this->tau,
            'off' => $this->off,
            'coordination' => $this->coordination,
            'kappa_known' => $this->kappaKnown,
            'kappa_unknown' => $this->kappaUnknown,
            'half_life_days' => $this->halfLifeDays,
            'member_kappa' => $this->memberKappa,
            'experience_offsets' => $this->experienceOffsets,
            'source_offsets' => $this->sourceOffsets,
            'event_offsets' => $this->eventOffsets,
            'repeat_log_ratio' => $this->repeatLogRatio,
            'scale_factors' => $this->scaleFactors,
            'quantiles' => $this->quantiles,
            'baseline_coordination' => $this->baselineCoordination,
            'baseline_quantiles' => $this->baselineQuantiles,
            'summary' => $this->summary,
            'puzzle_kappa' => $this->puzzleKappa,
            'coordination_curve' => $this->coordinationCurve,
            'calibration' => $this->calibration,
            'mean_absolute_z' => $this->meanAbsoluteZ,
            'scale_bands' => $this->scaleBands,
            'correction' => $this->correction?->toArray(),
        ];
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $halfLife = $data['half_life_days'] ?? null;

        return new self(
            modelVersion: self::int($data['model_version'] ?? 0),
            tau: self::float($data['tau'] ?? 0.5),
            off: array_values(array_filter(is_array($data['off'] ?? null) ? $data['off'] : [], 'is_string')),
            coordination: self::floats($data['coordination'] ?? []),
            kappaKnown: self::float($data['kappa_known'] ?? 3.0),
            kappaUnknown: self::float($data['kappa_unknown'] ?? 1.0),
            halfLifeDays: is_int($halfLife) || is_float($halfLife) ? (float) $halfLife : null,
            memberKappa: self::float($data['member_kappa'] ?? 5.0),
            experienceOffsets: self::floats($data['experience_offsets'] ?? []),
            sourceOffsets: self::floats($data['source_offsets'] ?? []),
            eventOffsets: self::floats($data['event_offsets'] ?? []),
            repeatLogRatio: self::float($data['repeat_log_ratio'] ?? log(0.9)),
            scaleFactors: self::floats($data['scale_factors'] ?? []),
            quantiles: self::quantileLists($data['quantiles'] ?? []),
            baselineCoordination: self::floats($data['baseline_coordination'] ?? []),
            baselineQuantiles: self::quantileLists($data['baseline_quantiles'] ?? []),
            summary: self::summaryOf($data['summary'] ?? []),
            puzzleKappa: self::float($data['puzzle_kappa'] ?? 20.0),
            coordinationCurve: self::pairs($data['coordination_curve'] ?? []),
            calibration: self::floats($data['calibration'] ?? []),
            meanAbsoluteZ: self::floats($data['mean_absolute_z'] ?? []),
            scaleBands: array_values(self::floats($data['scale_bands'] ?? [])),
            correction: self::int($data['model_version'] ?? 0) >= 3 ? GroupCorrection::fromArray($data['correction'] ?? null) : null,
        );
    }

    private static function int(mixed $value): int
    {
        return is_int($value) || is_float($value) || is_string($value) ? (int) $value : 0;
    }

    private static function float(mixed $value): float
    {
        return is_int($value) || is_float($value) || is_string($value) ? (float) $value : 0.0;
    }

    /**
     * @return array<int|string, float>
     */
    private static function floats(mixed $values): array
    {
        $floats = [];

        if (is_array($values)) {
            foreach ($values as $key => $value) {
                if (is_int($value) || is_float($value)) {
                    $floats[$key] = (float) $value;
                }
            }
        }

        return $floats;
    }

    /**
     * @return array<int|string, list<float>>
     */
    private static function quantileLists(mixed $values): array
    {
        $lists = [];

        if (is_array($values)) {
            foreach ($values as $key => $list) {
                if (is_array($list) && count($list) === 4) {
                    $lists[$key] = array_values(array_map(static fn (mixed $value): float => self::float($value), $list));
                }
            }
        }

        return $lists;
    }

    /**
     * @return array<int|string, list<float>>
     */
    private static function pairs(mixed $values): array
    {
        $lists = [];

        if (is_array($values)) {
            foreach ($values as $key => $list) {
                if (is_array($list) && count($list) === 2) {
                    $lists[$key] = array_values(array_map(static fn (mixed $value): float => self::float($value), $list));
                }
            }
        }

        return $lists;
    }

    /**
     * @return array<string, int|float|string>
     */
    private static function summaryOf(mixed $values): array
    {
        $summary = [];

        if (is_array($values)) {
            foreach ($values as $key => $value) {
                if (is_int($value) || is_float($value) || is_string($value)) {
                    $summary[(string) $key] = $value;
                }
            }
        }

        return $summary;
    }
}
