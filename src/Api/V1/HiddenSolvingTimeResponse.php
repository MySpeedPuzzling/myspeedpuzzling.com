<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * The answer of `POST /me/solving-times` with `hidden_until` / `hidden_until_round_id` (docs/features/hidden-results.md
 * §16): the result as it will be saved, plus when. A subclass, so a result shown at once is answered exactly as before -
 * not a key more.
 */
final class HiddenSolvingTimeResponse extends SolvingTimeResponse
{
    public function __construct(
        SolvingTimeResponse $result,
        // The moment it is shown (ISO 8601, UTC) - until then only its owner (and registered co-puzzlers) see it
        public string $hiddenUntil,
        // The round whose start shows it (the moment follows the round when the organiser moves it); null for a set time
        public null|string $hiddenUntilRoundId,
    ) {
        parent::__construct(
            timeId: $result->timeId,
            puzzleId: $result->puzzleId,
            timeSeconds: $result->timeSeconds,
            finishedAt: $result->finishedAt,
            firstAttempt: $result->firstAttempt,
            unboxed: $result->unboxed,
            comment: $result->comment,
            roundId: $result->roundId,
            competitionId: $result->competitionId,
            seriesId: $result->seriesId,
            prediction: $result->prediction,
            datePrecision: $result->datePrecision,
            piecesPlaced: $result->piecesPlaced,
            finishedLaterSeconds: $result->finishedLaterSeconds,
            timeLimitSeconds: $result->timeLimitSeconds,
            estimatedFinishLowSeconds: $result->estimatedFinishLowSeconds,
            estimatedFinishHighSeconds: $result->estimatedFinishHighSeconds,
            keptGoingSeconds: $result->keptGoingSeconds,
        );
    }
}
