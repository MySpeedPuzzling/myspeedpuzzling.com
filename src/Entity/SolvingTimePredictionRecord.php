<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\Table;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\DifficultySource;
use SpeedPuzzling\Web\Value\ImageKind;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Value\ImagePriorInput;
use SpeedPuzzling\Web\Value\LineUpEstimateBasis;
use SpeedPuzzling\Web\Value\PaceSource;
use SpeedPuzzling\Web\Value\PredictorKind;
use SpeedPuzzling\Web\Value\SolvingTimePrediction;
use SpeedPuzzling\Web\Value\TimePredictionMethod;
use SpeedPuzzling\Web\Value\TimePredictionSource;

/**
 * What one predictor of one model version predicted for a solo time - side by side with the other predictors
 * (docs/features/puzzle-intelligence/prediction-history.md, "Side by side"). The columns on puzzle_solving_time stay
 * the prediction that is shown; these rows are for comparing predictors and models (accuracy, calibration, Insights'
 * expected vs actual). Written live by SolvingTimePredictor and reconstructed by the prediction backfill; records no
 * domain event. Goes with its time (cascade).
 *
 * The `image` and `blend` rows (first tries only, Insights plan §5.4) say which picture estimate they rested on:
 * `imageModel` (+ version) + `imageKind` - null on a live row written while the puzzle had no estimate (predictable = false; the
 * backfill replaces it with a reconstruction once an out-of-fold estimate exists).
 *
 * The `group_shown` row of a pair/team result (groupShown(), docs/features/pair-team-predictions/README.md "Storage of
 * the shown pair/team prediction") also says whether it was shown rough (the gate applied - no "likely" range; the
 * model's own verdict stays in the window bucket), what it rested on, how many results the line-up had together and what it
 * was made for (`fingerprint` = GroupPredictionModel::fingerprint() - the edit and the daily run remove the row when the
 * time's own changes). Null on every other predictor's row.
 */
#[Entity]
#[Table(name: 'solving_time_prediction')]
#[UniqueConstraint(columns: ['time_id', 'predictor', 'model_version'])]
class SolvingTimePredictionRecord
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, enumType: TimePredictionSource::class)]
    public TimePredictionSource $source;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column]
    public bool $predictable;

    // personal (a repeat) / statistical (a first try); null when not predictable
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, nullable: true, enumType: TimePredictionMethod::class)]
    public null|TimePredictionMethod $method = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $predictedSeconds = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $range50Low = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $range50High = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $range80Low = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $range80High = null;

    // The puzzle difficulty (index scale, 1.0 = average) a first try was predicted with
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|float $difficultyUsed = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, nullable: true, enumType: DifficultySource::class)]
    public null|DifficultySource $difficultySource = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $kIndices = null;

    // What the pace of a first try rested on - the time verification leaves the 500-scaled one out
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, length: 20, nullable: true, enumType: PaceSource::class)]
    public null|PaceSource $paceSource = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|float $priorLog = null;

    // The calibration bucket of the window (WindowBucket::key()) - what the calibration report groups by
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 40, nullable: true)]
    public null|string $windowBucket = null;

    // image / blend rows: the estimate's model (ridge-siglip2-dinov2, ridge-siglip2-full), its version (which estimate
    // generation it was) and what the picture shows
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 50, nullable: true)]
    public null|string $imageModel = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 50, nullable: true)]
    public null|string $imageModelVersion = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, length: 20, nullable: true, enumType: ImageKind::class)]
    public null|ImageKind $imageKind = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column]
    public DateTimeImmutable $computedAt;

    // group_shown only: shown as rough - the model's flag (expected error above GroupPredictionModel::ROUGH_ERROR, or
    // none), or a puzzle without any difficulty unless the line-up's own earlier time carries it (step 1's gate)
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|bool $rough = null;

    // group_shown only: together / members / own_time
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, length: 20, nullable: true, enumType: LineUpEstimateBasis::class)]
    public null|LineUpEstimateBasis $basis = null;

    // group_shown only: the line-up's results the model counted at its last daily fit
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $resultsTogether = null;

    // group_shown only: what it was made for (GroupPredictionModel::fingerprint() of the time)
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 32, nullable: true)]
    public null|string $fingerprint = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public PuzzleSolvingTime $time,
        #[Immutable]
        #[Column(type: Types::STRING, enumType: PredictorKind::class)]
        public PredictorKind $predictor,
        #[Immutable]
        #[Column(type: Types::SMALLINT)]
        public int $modelVersion,
        SolvingTimePrediction $prediction,
        DateTimeImmutable $computedAt,
        null|ImagePriorInput $imageEstimate = null,
    ) {
        $this->record($prediction, $computedAt, $imageEstimate);
    }

    /**
     * The shown prediction of a pair/team result, made when it was added (GroupShownPredictor) - frozen: nothing records
     * into it again, only a changed fingerprint removes it.
     */
    public static function groupShown(
        UuidInterface $id,
        PuzzleSolvingTime $time,
        int $modelVersion,
        TimePredictionResult $result,
        bool $rough,
        LineUpEstimateBasis $basis,
        int $resultsTogether,
        string $fingerprint,
        DateTimeImmutable $computedAt,
    ): self {
        $record = new self($id, $time, PredictorKind::GroupShown, $modelVersion, SolvingTimePrediction::predicted($result, TimePredictionSource::Live, $modelVersion), $computedAt);
        $record->rough = $rough;
        $record->basis = $basis;
        $record->resultsTogether = max(0, min($resultsTogether, 32767));
        $record->fingerprint = $fingerprint;

        return $record;
    }

    /**
     * A reconstruction of the same predictor and model version replaces what was there (an edit made it obsolete, a
     * live image row was written without an estimate).
     */
    public function record(SolvingTimePrediction $prediction, DateTimeImmutable $computedAt, null|ImagePriorInput $imageEstimate = null): void
    {
        $result = $prediction->result;

        $this->source = $prediction->source;
        $this->predictable = $result !== null;
        $this->method = match (true) {
            $result === null => null,
            $result->isPersonalized => TimePredictionMethod::Personal,
            default => TimePredictionMethod::Statistical,
        };
        $this->predictedSeconds = $result?->predictedSeconds;
        $this->range50Low = $result?->rangeLowSeconds;
        $this->range50High = $result?->rangeHighSeconds;
        $this->range80Low = $result?->range80LowSeconds;
        $this->range80High = $result?->range80HighSeconds;
        $this->difficultyUsed = $result !== null && $result->isPersonalized === false ? $result->difficultyForPlayer : null;
        $this->difficultySource = $result?->difficultySource;
        $this->kIndices = $result?->kIndices;
        $this->paceSource = $result?->paceSource;
        $this->priorLog = $result?->priorLog;
        $this->windowBucket = $result?->windowBucket;
        $this->imageModel = $imageEstimate?->model;
        $this->imageModelVersion = $imageEstimate?->modelVersion;
        $this->imageKind = $imageEstimate?->kind;
        $this->computedAt = $computedAt;
    }

    /**
     * The stored prediction as a result - what v12 is built on when the row stays as it is (OwnRecordReconstructor). The
     * attempt and the last time are on the time's shown columns, not here. Null = not predictable.
     */
    public function result(): null|TimePredictionResult
    {
        if ($this->predictable === false || $this->predictedSeconds === null || $this->range50Low === null || $this->range50High === null) {
            return null;
        }

        return new TimePredictionResult(
            predictedSeconds: $this->predictedSeconds,
            rangeLowSeconds: $this->range50Low,
            rangeHighSeconds: $this->range50High,
            difficultyForPlayer: $this->difficultyUsed ?? 0.0,
            isPersonalized: $this->method === TimePredictionMethod::Personal,
            range80LowSeconds: $this->range80Low,
            range80HighSeconds: $this->range80High,
            difficultySource: $this->difficultySource,
            kIndices: $this->kIndices,
            priorLog: $this->priorLog,
            windowBucket: $this->windowBucket,
            paceSource: $this->paceSource,
        );
    }
}
