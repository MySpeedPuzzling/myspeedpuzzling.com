<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Everything SuspiciousTimeClassifier needs to judge one time. The scan builds it from
 * Query\GetSuspiciousTimeCandidates + Query\GetPlayerPaces, the form from the live prediction
 * (Services\SuspiciousTimes\SingleTimeSuspicionCheck). The evidence is added for raised times only.
 */
readonly final class SuspicionInput
{
    /**
     * Pair/team results carry the group model's prediction at most - baseline, difficulty and pace are one person's and
     * null for them.
     */
    public function __construct(
        public int $piecesCount,
        public int $seconds,
        public PuzzlingType $puzzlingType,
        // The prediction made without knowledge of the solve (stored: predictable = true)
        public null|int $predictedSeconds,
        // player_baseline for the piece count
        public null|int $baselineSeconds,
        // puzzle_difficulty.difficulty_score when its confidence is not insufficient
        public null|float $difficultyScore,
        // The player's relative pace (GetPlayerPaces): median of their other solo results' pace ÷ the community median
        public null|float $paceFactor,
        public PaceReferences $references,
        public null|SuspicionEvidence $evidence = null,
        // A personal prediction: the time of the attempt it was built on (prediction_last_time_seconds)
        public null|int $previousAttemptSeconds = null,
        // An earlier attempt of the puzzle - a pair/team: any earlier result of the same people - has a pending or
        // marked slow case
        public bool $previousAttemptRaisedSlow = false,
        // A moderator's bar for the puzzle (suspicious_time_puzzle_confirmation.slow_threshold, for its current piece
        // count): a slow time is raised only from this many times its expectation
        public null|float $slowThreshold = null,
        // Pair/team only: the daily run - or for the form GroupTimeExpectation - has answered: predictedSeconds, null = no
        // prediction possible. False = not yet (a new or just edited result): only the slow floor judges it
        public bool $groupPredictionMade = false,
        // Pair/team only: enough other pairs/teams were about as fast on the same puzzle
        // (SuspiciousTimeClassifier::AS_FAST_MIN_OTHER_LINE_UPS)
        public bool $otherLineUpsAsFast = false,
    ) {
    }

    public function withOtherLineUpsAsFast(): self
    {
        return new self(
            piecesCount: $this->piecesCount,
            seconds: $this->seconds,
            puzzlingType: $this->puzzlingType,
            predictedSeconds: $this->predictedSeconds,
            baselineSeconds: $this->baselineSeconds,
            difficultyScore: $this->difficultyScore,
            paceFactor: $this->paceFactor,
            references: $this->references,
            evidence: $this->evidence,
            previousAttemptSeconds: $this->previousAttemptSeconds,
            previousAttemptRaisedSlow: $this->previousAttemptRaisedSlow,
            slowThreshold: $this->slowThreshold,
            groupPredictionMade: $this->groupPredictionMade,
            otherLineUpsAsFast: true,
        );
    }

    public function withEvidence(SuspicionEvidence $evidence): self
    {
        return new self(
            piecesCount: $this->piecesCount,
            seconds: $this->seconds,
            puzzlingType: $this->puzzlingType,
            predictedSeconds: $this->predictedSeconds,
            baselineSeconds: $this->baselineSeconds,
            difficultyScore: $this->difficultyScore,
            paceFactor: $this->paceFactor,
            references: $this->references,
            evidence: $evidence,
            previousAttemptSeconds: $this->previousAttemptSeconds,
            previousAttemptRaisedSlow: $this->previousAttemptRaisedSlow,
            slowThreshold: $this->slowThreshold,
            groupPredictionMade: $this->groupPredictionMade,
            otherLineUpsAsFast: $this->otherLineUpsAsFast,
        );
    }

    /**
     * The same time judged as if it had no prediction - by the baseline, the pace or the community.
     */
    public function withoutPrediction(): self
    {
        return new self(
            piecesCount: $this->piecesCount,
            seconds: $this->seconds,
            puzzlingType: $this->puzzlingType,
            predictedSeconds: null,
            baselineSeconds: $this->baselineSeconds,
            difficultyScore: $this->difficultyScore,
            paceFactor: $this->paceFactor,
            references: $this->references,
            evidence: $this->evidence,
            slowThreshold: $this->slowThreshold,
            groupPredictionMade: $this->groupPredictionMade,
            otherLineUpsAsFast: $this->otherLineUpsAsFast,
        );
    }

    /**
     * The community pace of the time's range and puzzling type.
     */
    public function reference(): null|PaceReference
    {
        return $this->references->for($this->piecesCount, $this->puzzlingType);
    }

    /**
     * The community solo pace of a piece count - what makes piece counts comparable for a player.
     */
    public function soloReference(int $piecesCount): null|PaceReference
    {
        return $this->references->for($piecesCount, PuzzlingType::Solo);
    }

    public function isSolo(): bool
    {
        return $this->puzzlingType === PuzzlingType::Solo;
    }
}
