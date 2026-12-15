<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChangeHistory;

/**
 * What v13 knows about one player at one moment (GetPlayerUsualChange): its fit and their solves - the same for every puzzle
 * of a list.
 */
readonly final class PlayerUsualChange
{
    public function __construct(
        private UsualChangeModel $model,
        private UsualChangeHistory $history,
        // Seconds since the epoch, wall time
        private float $solved,
        private float $tracked,
    ) {
    }

    /**
     * v12's repeat moved by how the player's times usually change; $v7Seconds = v7's prediction of the same repeat. Null =
     * not a repeat as far as was known then.
     */
    public function apply(string $puzzleId, TimePredictionResult $v12, int $v7Seconds): null|TimePredictionResult
    {
        $last = $v12->isPersonalized ? $this->history->last($puzzleId, $this->solved, $this->tracked) : null;

        return $last !== null ? $this->model->apply($v12, $v7Seconds, $last, $this->history->known($last, $this->solved, $this->tracked)) : null;
    }
}
