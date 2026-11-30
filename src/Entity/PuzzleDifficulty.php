<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\OneToOne;
use JetBrains\PhpStorm\Immutable;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\MetricConfidence;

#[Entity]
#[Index(columns: ['difficulty_tier'])]
class PuzzleDifficulty
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|float $difficultyScore = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $difficultyTier = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column]
    public string $confidence = MetricConfidence::Insufficient->value;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => 0])]
    public int $sampleSize = 0;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|float $memorabilityScore = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|float $skillSensitivityScore = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|float $predictabilityScore = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|float $boxDependenceScore = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|float $improvementCeilingScore = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|float $indicesP25 = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|float $indicesP75 = null;

    // Sum of the natural logs of the sample_size difficulty indices (k) - with k the input of a shrunk
    // difficulty on read; null until the batch has computed the row with as-of indices
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|float $sumLogIndices = null;

    // Censored first tries behind the score: unfinished results ("at least the time limit ÷ the solver's pace") of
    // players without a timed first attempt - counted toward the score's minimum and confidence, never in sample_size
    // or sum_log_indices (docs/features/puzzle-intelligence/README.md "Unfinished results")
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => 0])]
    public int $censoredCount = 0;

    // The score is only a lower bound: more than half of the solvers stopped (unfinished) above every finished index,
    // so the Kaplan-Meier median is never reached and the median of the indices and bounds stands in
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $isLowerBound = false;

    // The puzzle's finished difficulty prior as of the last daily fit: a copy of difficulty_prior_puzzle.prior_log on the
    // row the Puzzle Picker reads for every candidate anyway (StatisticalInputsSql::centreSql()) - kept equal by
    // PredictionModelRecalculator::syncDifficultyPriors() (the fit, the batch after the difficulty step) and the
    // incremental insert
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|float $priorLog = null;

    // The blend predictor's prior (difficulty_prior_puzzle.blend_prior_log: the image estimate first, Insights 5d) - kept
    // equal the same way, for the Picker and bulk readers once the estimates are shown (Insights Phase 6)
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|float $blendPriorLog = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column]
    public DateTimeImmutable $computedAt;

    public function __construct(
        #[Id]
        #[Immutable]
        #[OneToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        public Puzzle $puzzle,
        DateTimeImmutable $computedAt,
    ) {
        $this->computedAt = $computedAt;
    }

    public function updateDifficulty(
        null|float $difficultyScore,
        MetricConfidence $confidence,
        int $sampleSize,
        DateTimeImmutable $computedAt,
        null|float $indicesP25 = null,
        null|float $indicesP75 = null,
        null|float $sumLogIndices = null,
    ): void {
        $this->difficultyScore = $difficultyScore;
        $this->difficultyTier = $difficultyScore !== null ? DifficultyTier::fromScore($difficultyScore)->value : null;
        $this->confidence = $confidence->value;
        $this->sampleSize = $sampleSize;
        $this->indicesP25 = $indicesP25;
        $this->indicesP75 = $indicesP75;
        $this->sumLogIndices = $sumLogIndices;
        $this->computedAt = $computedAt;
    }

    public function updateDerivedMetrics(
        null|float $memorabilityScore,
        null|float $skillSensitivityScore,
        null|float $predictabilityScore,
        null|float $boxDependenceScore,
        null|float $improvementCeilingScore,
    ): void {
        $this->memorabilityScore = $memorabilityScore;
        $this->skillSensitivityScore = $skillSensitivityScore;
        $this->predictabilityScore = $predictabilityScore;
        $this->boxDependenceScore = $boxDependenceScore;
        $this->improvementCeilingScore = $improvementCeilingScore;
    }
}
