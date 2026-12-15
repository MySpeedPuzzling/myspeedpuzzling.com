<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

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
        // v10 (E9, measured only - not read live yet): the player's shrunk miss after 60+ day breaks minus after shorter
        // ones (the statistical centre's log residuals of their earlier repeats), and their solves of the puzzle in the
        // 60 days before the last one
        public float $forgetting = 0.0,
        public int $practice = 0,
        public float $bias = 0.0,
        public float $longMiss = 0.0,
    ) {
    }

    /**
     * From a row carrying StatisticalInputsSql::repeatVolumeColumns() (repeat_solo_solves, repeat_group_solves) and the
     * puzzle's masked brand (repeat_brand_id, StatisticalInputsSql::CANDIDATE_PUZZLE_COLUMNS) - null when the row has no
     * volumes (a statement that did not ask for them).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row, int $previousSolves, int $gapDays, float $spread, int $piecesCount): null|self
    {
        $solo = $row['repeat_solo_solves'] ?? null;
        $groups = $row['repeat_group_solves'] ?? null;

        if (!is_numeric($solo) || !is_numeric($groups)) {
            return null;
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
        );
    }
}
