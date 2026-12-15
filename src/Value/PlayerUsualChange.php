<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChange;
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
        private float $now,
        // The moment of a past solve: only what was known then counts. Null = everything stored, also a solve dated later
        // than now (midnight of a day that has not begun in UTC yet) - as v7's and v12's readers count it
        private null|SolveMoment $before = null,
    ) {
    }

    /**
     * v12's repeat moved by how the player's times usually change; $v7Seconds = v7's prediction of the same repeat. Null =
     * not a repeat as far as was known then.
     */
    public function apply(string $puzzleId, TimePredictionResult $v12, int $v7Seconds): null|TimePredictionResult
    {
        [$solved, $tracked] = $this->before !== null ? [UsualChange::epoch($this->before->solvedAt), UsualChange::epoch($this->before->trackedAt)] : [INF, INF];
        $last = $v12->isPersonalized ? $this->history->last($puzzleId, $solved, $tracked, $this->before === null ? $this->now : null) : null;

        return $last !== null ? $this->model->apply($v12, $v7Seconds, $last, $this->history->known($last, $solved, $tracked)) : null;
    }
}
