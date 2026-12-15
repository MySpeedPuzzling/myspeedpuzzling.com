<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerRepeatTerms;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\StatisticalInputsSql;

/**
 * What v9's repeat correction (RepeatCorrectionModel, README "Candidate v9") reads about one repeat - every number as of
 * the solve (the reconstructor's "only data before the solve" rule), from one definition in three places: the daily fit
 * (RepeatHistory), the live statements (StatisticalInputsSql::repeatVolumeColumns()) and the reconstruction.
 *
 * - $previousSolves: the player's solves of the puzzle before this one (the personal prediction's rule: solo, not
 *   suspicious, not unboxed, with seconds) - the same count v8's attempt group reads
 * - $gapDays: whole days since the last of them
 * - $soloSolves: the player's solo solves of any puzzle before this one (the same rule)
 * - $groupSolves: the pair / team results the player was a member of before this one (not suspicious, with seconds)
 * - $brandId: the puzzle's brand - null for a secret puzzle (StatisticalInputsSql::NOT_SECRET, at the real present)
 * - $spread, $group: the player's repeat spread and the puzzle's size group (v8's window keys)
 * - $bias, $longMiss: v10's player terms (PlayerRepeatTerms) - the shrunk mean of the player's last 20 clipped repeat
 *   residuals and of those after 60+ day breaks, strictly before the solve; 0.0 for a v9 reader (v9's model has no
 *   coefficient for them)
 */
readonly final class RepeatCorrectionInputs
{
    public function __construct(
        public int $previousSolves,
        public int $gapDays,
        public int $soloSolves,
        public int $groupSolves,
        public null|string $brandId,
        public float $spread,
        public PiecesGroup $group,
        public float $bias,
        public float $longMiss,
    ) {
    }

    /**
     * From a row carrying StatisticalInputsSql::repeatVolumeColumns() (repeat_solo_solves, repeat_group_solves) and the
     * puzzle's masked brand (repeat_brand_id, StatisticalInputsSql::CANDIDATE_PUZZLE_COLUMNS) - null when the row has no
     * volumes (a statement that did not ask for them).
     *
     * $recentResiduals: null for v9 (its model has no player terms - zeros); for v10 the player's last residuals the reader
     * already has (RepeatResiduals::fromJson() - the bias, PlayerRepeatTerms::bias()) and the row must carry
     * repeat_long_pairs (StatisticalInputsSql::repeatLongMissColumn()) - null when it does not: v10 is never computed on
     * zeros it did not read.
     *
     * @param array<string, mixed> $row
     * @param null|list<float> $recentResiduals
     */
    public static function fromRow(array $row, int $previousSolves, int $gapDays, float $spread, int $piecesCount, null|array $recentResiduals): null|self
    {
        $solo = $row['repeat_solo_solves'] ?? null;
        $groups = $row['repeat_group_solves'] ?? null;

        if (!is_numeric($solo) || !is_numeric($groups)) {
            return null;
        }

        [$bias, $longMiss] = [0.0, 0.0];

        if ($recentResiduals !== null) {
            $longMiss = array_key_exists(StatisticalInputsSql::REPEAT_LONG_MISS_KEY, $row) ? PlayerRepeatTerms::longMissFromJson($row[StatisticalInputsSql::REPEAT_LONG_MISS_KEY]) : null;

            if ($longMiss === null) {
                return null;
            }

            $bias = PlayerRepeatTerms::bias($recentResiduals);
        }

        $brand = $row['repeat_brand_id'] ?? null;

        return new self(
            $previousSolves,
            $gapDays,
            (int) $solo,
            (int) $groups,
            is_string($brand) && $brand !== '' ? $brand : null,
            $spread,
            PiecesGroup::fromPiecesCount($piecesCount),
            $bias,
            $longMiss,
        );
    }
}
