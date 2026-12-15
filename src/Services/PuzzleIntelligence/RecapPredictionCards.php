<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use SpeedPuzzling\Web\Query\GetPlayerOwnRecord;
use SpeedPuzzling\Web\Query\GetPlayerPrediction;
use SpeedPuzzling\Web\Query\GetPredictionBasis;
use SpeedPuzzling\Web\Query\GetPredictionTrackRecord;
use SpeedPuzzling\Web\Query\GetRecapGoodNewsFacts;
use SpeedPuzzling\Web\Results\RecapPredictionCard;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\PredictionBasis;
use SpeedPuzzling\Web\Value\PuzzlingBreak;
use SpeedPuzzling\Web\Value\ShownPredictionModel;
use SpeedPuzzling\Web\Value\SolveMoment;

/**
 * Reads what the recap's prediction card needs besides the stored prediction (the basis row, the last solve's date,
 * the next try) and builds it - for the recap (AddedTimeRecapController) and its "Why?" sheet in the apps
 * (AddedTimeRecapPredictionController). Statements: 2 (basis, the record's dots) + 1 for a repeat (the last solve's date) + 1
 * for a version that counts the time away from puzzling (v12; + 2 after a break of 30+ days), and only on the
 * recap itself 2 for the good-news line + the puzzle page's own prediction for the next try
 * (GetPlayerPrediction::forPuzzle(), and 1 for the player's best time it is put next to).
 */
readonly final class RecapPredictionCards
{
    public function __construct(
        private GetPredictionBasis $getPredictionBasis,
        private GetPlayerPrediction $getPlayerPrediction,
        private GetRecapGoodNewsFacts $getRecapGoodNewsFacts,
        private GetPlayerOwnRecord $getPlayerOwnRecord,
        private GetPredictionTrackRecord $getPredictionTrackRecord,
        private RecapPredictionCardBuilder $builder,
    ) {
    }

    /**
     * @param bool $full        the whole card - basis line, "Why?" facts (the player's earlier times, their dates, the
     *                          expected speed-up): only for the player themselves or an admin (who must see what the
     *                          player saw). Anybody else gets the time, our prediction and the bar, and nothing of the
     *                          player's history is read
     * @param bool $withNextTry the player's own prediction for their next try (the one the puzzle page shows now) -
     *                          only for the player themselves
     * @param bool $withGoodNews the line with one good fact about the solve - not on the "Why?" sheet, which has no
     *                          headline either
     */
    public function forSolve(SolvedPuzzleDetail $solve, TimePredictionResult $prediction, bool $full, bool $withNextTry, bool $withGoodNews = true): null|RecapPredictionCard
    {
        if ($solve->time === null || $prediction->predictedSeconds <= 0) {
            return null;
        }

        $basis = $full ? ($this->getPredictionBasis->ofTime($solve->timeId) ?? PredictionBasis::none()) : PredictionBasis::none();

        $lastSolve = $full && $prediction->isPersonalized && $prediction->lastTimeSeconds !== null
            ? $this->getPredictionBasis->lastSolve($solve->playerId, $solve->puzzleId, $solve->timeId, $prediction->lastTimeSeconds)
            : ['date' => null, 'day_known' => false];
        // The break is counted in whole months: only between two solves whose days are known (not an import known to the
        // month or the year)
        $breakCountable = $lastSolve['day_known'] && $solve->datePrecision === DatePrecision::Day;

        $nextTry = $full && $withNextTry ? $this->getPlayerPrediction->forPuzzle($solve->playerId, $solve->puzzleId) : null;

        $backDated = self::isBackDated($solve);

        return $this->builder->build(
            prediction: $prediction,
            timeSeconds: $solve->time,
            piecesCount: $solve->piecesCount,
            backDated: $backDated,
            basis: $basis,
            goodNewsFacts: $full && $withGoodNews && !$backDated ? $this->getRecapGoodNewsFacts->ofTime($solve->timeId) : null,
            lastSolveDate: $lastSolve['date'],
            nextTry: $nextTry !== null && $nextTry->predictedSeconds > 0 ? $nextTry : null,
            nextTryBest: $nextTry?->isPersonalized === true ? $this->getPredictionBasis->bestTime($solve->playerId, $solve->puzzleId) : null,
            full: $full,
            awayDays: $full && !$backDated && in_array($basis->modelVersion, ShownPredictionModel::AWAY_COUNTING_VERSIONS, true)
                ? $this->awayDaysThatCounted($solve, $prediction->isPersonalized)
                : null,
            record: $full && !$backDated ? $this->getPredictionTrackRecord->asOfTime($solve->timeId) : null,
            solvedAt: $breakCountable ? $solve->finishedAt ?? $solve->trackedAt : null,
        );
    }

    /**
     * The days since the player was last here, when they made us noticeably less sure of this prediction - what the line
     * about the break says. Null = no break (PuzzlingBreak), an unknown day, or the break changed too little: the widening is
     * worked out again from the player's record at that moment and the current fit (the stored row keeps only the result),
     * and the stored range must not be narrower than the one without the player's record - a steady player's can be.
     */
    private function awayDaysThatCounted(SolvedPuzzleDetail $solve, bool $repeat): null|int
    {
        if ($solve->datePrecision !== DatePrecision::Day || $solve->trackedAt === null) {
            return null;
        }

        $days = $this->getPredictionBasis->awayDays($solve->playerId, $solve->timeId);

        if (PuzzlingBreak::ofDays($days) === null) {
            return null;
        }

        $widened = $this->getPlayerOwnRecord->ofPlayer($solve->playerId, $solve->timeId, SolveMoment::of($solve->finishedAt, $solve->trackedAt))?->widenedByBreak($repeat, $solve->piecesCount);

        return $widened !== null && $widened >= PuzzlingBreak::NOTICEABLE_WIDENING && $this->getPredictionBasis->rangeWidening($solve->timeId) >= 1.0 ? $days : null;
    }

    /**
     * Solved before the day before it was added - SolvingTimePredictor::isSolvedRecently()'s rule: such a solve was
     * never predicted live, so its card gives no verdict
     */
    public static function isBackDated(SolvedPuzzleDetail $solve): bool
    {
        return $solve->finishedAt !== null && $solve->trackedAt !== null
            && $solve->finishedAt < $solve->trackedAt->setTime(0, 0)->modify('-1 day');
    }
}
