<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecord;

/**
 * What v12 knows about one player at one moment (GetPlayerOwnRecord): its fit, their last results of each kind and the days
 * they puzzled - the same for every puzzle of a list.
 */
readonly final class PlayerOwnRecord
{
    /**
     * @param list<OwnResult> $firstTries newest first
     * @param list<OwnResult> $repeats newest first
     * @param list<int> $days newest first
     */
    public function __construct(
        private OwnRecordModel $model,
        private array $firstTries,
        private array $repeats,
        private array $days,
        private int $day,
    ) {
    }

    /**
     * The prediction with the player's own record: v7's of a first try or v11's of a repeat ($gapDays since their last solve
     * of the puzzle; null = unknown, then a repeat has none).
     */
    public function apply(TimePredictionResult $base, int $piecesCount, null|int $gapDays): null|TimePredictionResult
    {
        if ($base->isPersonalized !== ($gapDays !== null)) {
            return null;
        }

        $inputs = OwnRecord::inputs(
            $base->isPersonalized ? $this->repeats : $this->firstTries,
            PiecesGroup::fromPiecesCount($piecesCount),
            $this->days,
            $this->day,
        );

        return $this->model->part($base->isPersonalized)->apply($base, $inputs, $gapDays);
    }
}
