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
     * @param list<array{0: int, 1: int}> $days solved, recorded - newest solved first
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
     * How much wider the break from puzzling that this solve ends makes its range - the factor with it against the one
     * without it, within the factor's bounds (1.1 = 10 % wider)
     */
    public function widenedByBreak(bool $repeat, int $piecesCount): float
    {
        $inputs = $this->inputs($repeat, $piecesCount);
        $part = $this->model->part($repeat);

        return $part->factor($inputs) / $part->factor(new OwnRecordInputs($inputs->own, $inputs->record, $inputs->sizeRecord, 0.0, $inputs->returning));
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

        return $this->model->part($base->isPersonalized)->apply($base, $this->inputs($base->isPersonalized, $piecesCount), $gapDays);
    }

    private function inputs(bool $repeat, int $piecesCount): OwnRecordInputs
    {
        return OwnRecord::inputs(
            $repeat ? $this->repeats : $this->firstTries,
            PiecesGroup::fromPiecesCount($piecesCount),
            $this->days,
            $this->day,
        );
    }
}
