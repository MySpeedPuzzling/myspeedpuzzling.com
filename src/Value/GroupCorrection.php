<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Model v3's correction of v2's pair/team centre (docs/features/pair-team-predictions/README.md "Model v3"): explicit,
 * explainable terms - what a residual lab on production's stored v2 predictions (2026-12-12) found v2 still misses:
 *
 * ln t̂₃ = ln t̂₂ + a + Σ βⱼ xⱼ + the offset of the puzzle's brand × the size class (2, 3, 4+; shrunk toward 0)
 *
 * with xⱼ (TERMS, each behind its part - GroupModelParameters::V3_PARTS):
 * - corr_puzzle: the picture estimate (0 without one), ln D v2 used, ln pieces;
 * - corr_volume: ln(1 + the fewest solo results of a registered member before), ln(1 + the most), members with none;
 * - corr_situation: at an event, a repeat (the lab's "no index" flag - stored rows carry k only for first tries);
 * - corr_team: the pair's/team's earlier v2 residuals faded (half-life TEAM_HALF_LIFE_DAYS), Σ w r ÷ (Σ w + TEAM_PSEUDO_WEIGHT);
 * - corr_guests: guests in the pair/team;
 * - corr_history: min(earlier results together, 20) ÷ 20, more than LONG_BREAK_DAYS since the previous one;
 * - corr_interactions: ln D × [4+], ln D × [3], picture × [4+], guests × first try, ln pieces × [4+], first try × [4+],
 *   event × [4+];
 * - corr_unrated: the puzzle had no difficulty index before (k = 0) - not in the lab's design, the ablation decides.
 * A switched-off part has no coefficient, so it adds nothing. Fitted by Group\GroupCorrectionFitter in the daily group
 * job on v2's sequential (as-of) residuals; stored in v3's fit JSON (`correction`). Never shown: the forward path and the
 * frozen `group_shown` rows stay v2 (MODEL_VERSION), v3 lives only in the daily job's side-by-side rows.
 */
readonly final class GroupCorrection
{
    public const string INTERCEPT = 'intercept';

    /** The terms in the design's order, each with the part that keeps it */
    public const array TERMS = [
        'prior' => GroupModelParameters::PART_CORRECTION_PUZZLE,
        'log_difficulty' => GroupModelParameters::PART_CORRECTION_PUZZLE,
        'log_pieces' => GroupModelParameters::PART_CORRECTION_PUZZLE,
        'solo_min' => GroupModelParameters::PART_CORRECTION_VOLUME,
        'solo_max' => GroupModelParameters::PART_CORRECTION_VOLUME,
        'no_solo' => GroupModelParameters::PART_CORRECTION_VOLUME,
        'event' => GroupModelParameters::PART_CORRECTION_SITUATION,
        'repeat' => GroupModelParameters::PART_CORRECTION_SITUATION,
        'team' => GroupModelParameters::PART_CORRECTION_TEAM,
        'guests' => GroupModelParameters::PART_CORRECTION_GUESTS,
        'together' => GroupModelParameters::PART_CORRECTION_HISTORY,
        'long_break' => GroupModelParameters::PART_CORRECTION_HISTORY,
        'difficulty_x_four' => GroupModelParameters::PART_CORRECTION_INTERACTIONS,
        'difficulty_x_three' => GroupModelParameters::PART_CORRECTION_INTERACTIONS,
        'prior_x_four' => GroupModelParameters::PART_CORRECTION_INTERACTIONS,
        'guests_x_first' => GroupModelParameters::PART_CORRECTION_INTERACTIONS,
        'pieces_x_four' => GroupModelParameters::PART_CORRECTION_INTERACTIONS,
        'first_x_four' => GroupModelParameters::PART_CORRECTION_INTERACTIONS,
        'event_x_four' => GroupModelParameters::PART_CORRECTION_INTERACTIONS,
        'unrated' => GroupModelParameters::PART_CORRECTION_UNRATED,
    ];

    public const float TEAM_HALF_LIFE_DAYS = 180.0;
    public const float TEAM_PSEUDO_WEIGHT = 2.0;
    public const int TOGETHER_CAP = 20;
    public const float LONG_BREAK_DAYS = 180.0;

    /**
     * @param array<string, float> $coefficients by term (INTERCEPT and TERMS' keys) - a missing term adds nothing
     * @param array<string, float> $offsets by "brand id|size class" (offsetKey())
     * @param array<string, int|float|string> $summary
     */
    public function __construct(
        public array $coefficients,
        public array $offsets = [],
        public array $summary = [],
    ) {
    }

    /**
     * Every term's value of a result (TERMS' keys) - whatever is switched on.
     *
     * @return array<string, float>
     */
    public static function terms(GroupCorrectionInputs $in): array
    {
        $size = $in->sizeClass();
        $four = $size >= 4 ? 1.0 : 0.0;
        $three = $size === 3 ? 1.0 : 0.0;
        $first = $in->first ? 1.0 : 0.0;
        $event = $in->competition ? 1.0 : 0.0;
        $prior = $in->imageLog ?? 0.0;
        $logPieces = log(max(1, $in->pieces));

        return [
            'prior' => $prior,
            'log_difficulty' => $in->logDifficulty,
            'log_pieces' => $logPieces,
            'solo_min' => log(1.0 + max(0, $in->soloMin)),
            'solo_max' => log(1.0 + max(0, $in->soloMax)),
            'no_solo' => (float) $in->soloNone,
            'event' => $event,
            'repeat' => 1.0 - $first,
            'team' => $in->teamResidual,
            'guests' => (float) $in->guests,
            'together' => min($in->experience, self::TOGETHER_CAP) / (float) self::TOGETHER_CAP,
            'long_break' => $in->daysSinceTeam !== null && $in->daysSinceTeam > self::LONG_BREAK_DAYS ? 1.0 : 0.0,
            'difficulty_x_four' => $in->logDifficulty * $four,
            'difficulty_x_three' => $in->logDifficulty * $three,
            'prior_x_four' => $prior * $four,
            'guests_x_first' => $in->guests * $first,
            'pieces_x_four' => $logPieces * $four,
            'first_x_four' => $first * $four,
            'event_x_four' => $event * $four,
            'unrated' => $in->k === 0 ? 1.0 : 0.0,
        ];
    }

    public static function offsetKey(GroupCorrectionInputs $in): null|string
    {
        return $in->brandId !== null ? $in->brandId . '|' . $in->sizeClass() : null;
    }

    /**
     * The shift of v2's log centre.
     */
    public function shift(GroupCorrectionInputs $in): float
    {
        $shift = $this->coefficients[self::INTERCEPT] ?? 0.0;

        foreach (self::terms($in) as $term => $value) {
            $shift += ($this->coefficients[$term] ?? 0.0) * $value;
        }

        $key = self::offsetKey($in);

        if ($key !== null) {
            $shift += $this->offsets[$key] ?? 0.0;
        }

        return $shift;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'coefficients' => $this->coefficients,
            'offsets' => $this->offsets,
            'summary' => $this->summary,
        ];
    }

    public static function fromArray(mixed $data): null|self
    {
        if (!is_array($data)) {
            return null;
        }

        $coefficients = self::floats($data['coefficients'] ?? null);

        if ($coefficients === []) {
            return null;
        }

        $summary = [];

        foreach (is_array($data['summary'] ?? null) ? $data['summary'] : [] as $key => $value) {
            if (is_string($key) && (is_int($value) || is_float($value) || is_string($value))) {
                $summary[$key] = $value;
            }
        }

        return new self($coefficients, self::floats($data['offsets'] ?? null), $summary);
    }

    /**
     * @return array<string, float>
     */
    private static function floats(mixed $value): array
    {
        $floats = [];

        foreach (is_array($value) ? $value : [] as $key => $number) {
            if (is_string($key) && (is_int($number) || is_float($number))) {
                $floats[$key] = (float) $number;
            }
        }

        return $floats;
    }
}
