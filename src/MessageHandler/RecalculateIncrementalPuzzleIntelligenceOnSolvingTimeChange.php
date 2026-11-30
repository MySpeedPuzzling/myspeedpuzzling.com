<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Events\PuzzleSolved;
use SpeedPuzzling\Web\Events\PuzzleSolvingTimeDeleted;
use SpeedPuzzling\Web\Events\PuzzleSolvingTimeModified;
use SpeedPuzzling\Web\Events\PuzzleSolvingTimeMovedToOtherPuzzle;
use SpeedPuzzling\Web\Message\RecalculateDerivedMetricsForPuzzle;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\ImprovementRatioCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerBaselineCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleDifficultyCalculator;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\MetricConfidence;
use SpeedPuzzling\Web\Value\PuzzlingType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class RecalculateIncrementalPuzzleIntelligenceOnSolvingTimeChange
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private PlayerBaselineCalculator $baselineCalculator,
        private PuzzleDifficultyCalculator $difficultyCalculator,
        private ImprovementRatioCalculator $improvementRatioCalculator,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(PuzzleSolved|PuzzleSolvingTimeModified|PuzzleSolvingTimeDeleted|PuzzleSolvingTimeMovedToOtherPuzzle $event): void
    {
        $puzzleId = $event->puzzleId->toString();

        // A result moved to another puzzle is gone from the one it left, like a deleted one
        if ($event instanceof PuzzleSolvingTimeDeleted || $event instanceof PuzzleSolvingTimeMovedToOtherPuzzle) {
            // No tracker = an imported event result nobody claimed - a pair's or team's, nothing of anybody's solo metrics
            if ($event->playerId === null) {
                return;
            }

            $playerId = $event->playerId->toString();
            $piecesCount = $event->piecesCount;
        } else {
            $row = $this->connection->fetchAssociative("
                SELECT pst.player_id, p.pieces_count, pst.puzzling_type
                FROM puzzle_solving_time pst
                JOIN puzzle p ON p.id = pst.puzzle_id
                WHERE pst.id = :timeId
            ", ['timeId' => $event->puzzleSolvingTimeId->toString()]);

            if ($row === false) {
                return;
            }

            // Only solo solves affect intelligence metrics - and only somebody's: an imported single person nobody has
            // claimed is nobody's (docs/features/event-results-import/solo-and-relays.md §1)
            if ($row['puzzling_type'] !== PuzzlingType::Solo->value || !is_string($row['player_id'])) {
                return;
            }

            $playerId = $row['player_id'];
            /** @var int|string $rawPiecesCount */
            $rawPiecesCount = $row['pieces_count'];
            $piecesCount = (int) $rawPiecesCount;
        }

        $now = $this->clock->now();

        // Tier 1: Recalculate player baseline for the affected piece count
        $baseline = $this->baselineCalculator->calculateForPlayer($playerId, $piecesCount);

        if ($baseline !== null) {
            $this->upsertBaseline($playerId, $piecesCount, $baseline['baseline_seconds'], $baseline['qualifying_count'], $now);
        }

        // Tier 1: Recalculate puzzle difficulty - from the pace history, so only once it is built: before
        // that (right after the deploy) the stored difficulty stays, never replaced by an empty one
        $difficulty = $this->difficultyCalculator->calculateForPuzzleOnBuiltPaceHistory($puzzleId);

        if ($difficulty !== null) {
            $this->upsertDifficulty($puzzleId, $difficulty, $now);
        }

        // Tier 1: Recalculate player improvement ratios (if player has repeat solves)
        $repeatSolveCount = $this->countPlayerSoloSolvesOnPuzzle($playerId, $puzzleId);

        if ($repeatSolveCount > 1) {
            $ratios = $this->improvementRatioCalculator->calculateForPlayer($playerId);
            $this->upsertPlayerImprovementRatios($playerId, $ratios, $now);
        }

        // Tier 2: Dispatch async derived metrics recalculation
        if ($difficulty !== null && $difficulty['difficulty_score'] !== null) {
            $this->messageBus->dispatch(new RecalculateDerivedMetricsForPuzzle(Uuid::fromString($puzzleId)));
        }
    }

    private function upsertBaseline(string $playerId, int $piecesCount, int $baselineSeconds, int $qualifyingCount, \DateTimeImmutable $now): void
    {
        $this->connection->executeStatement("
            INSERT INTO player_baseline (id, player_id, pieces_count, baseline_seconds, qualifying_solves_count, baseline_type, computed_at)
            VALUES (gen_uuid_v7(), :playerId, :piecesCount, :baselineSeconds, :qualifyingCount, 'direct', :now)
            ON CONFLICT (player_id, pieces_count) DO UPDATE SET
                baseline_seconds = EXCLUDED.baseline_seconds,
                qualifying_solves_count = EXCLUDED.qualifying_solves_count,
                baseline_type = EXCLUDED.baseline_type,
                computed_at = EXCLUDED.computed_at
        ", [
            'playerId' => $playerId,
            'piecesCount' => $piecesCount,
            'baselineSeconds' => $baselineSeconds,
            'qualifyingCount' => $qualifyingCount,
            'now' => $now->format('Y-m-d H:i:s'),
        ]);
    }

    private function countPlayerSoloSolvesOnPuzzle(string $playerId, string $puzzleId): int
    {
        /** @var int|string $count */
        $count = $this->connection->fetchOne("
            SELECT COUNT(*)
            FROM puzzle_solving_time
            WHERE player_id = :playerId
                AND puzzle_id = :puzzleId
                AND puzzling_type = 'solo'
                AND suspicious = false
                AND seconds_to_solve IS NOT NULL
                AND unboxed = false
        ", ['playerId' => $playerId, 'puzzleId' => $puzzleId]);

        return (int) $count;
    }

    /**
     * @param list<array{from_attempt: int, median_ratio: float, sample_size: int}> $ratios
     */
    private function upsertPlayerImprovementRatios(string $playerId, array $ratios, \DateTimeImmutable $now): void
    {
        foreach ($ratios as $ratio) {
            $this->connection->executeStatement("
                INSERT INTO player_improvement_ratio (id, player_id, from_attempt, median_ratio, sample_size, computed_at)
                VALUES (gen_uuid_v7(), :playerId, :fromAttempt, :medianRatio, :sampleSize, :now)
                ON CONFLICT (player_id, from_attempt) DO UPDATE SET
                    median_ratio = EXCLUDED.median_ratio,
                    sample_size = EXCLUDED.sample_size,
                    computed_at = EXCLUDED.computed_at
            ", [
                'playerId' => $playerId,
                'fromAttempt' => $ratio['from_attempt'],
                'medianRatio' => $ratio['median_ratio'],
                'sampleSize' => $ratio['sample_size'],
                'now' => $now->format('Y-m-d H:i:s'),
            ]);
        }
    }

    /**
     * @param array{difficulty_score: float|null, difficulty_tier: DifficultyTier|null, confidence: MetricConfidence, sample_size: int, indices_p25: float|null, indices_p75: float|null, sum_log_indices: float, censored_count: int, is_lower_bound: bool} $result
     */
    private function upsertDifficulty(string $puzzleId, array $result, \DateTimeImmutable $now): void
    {
        $this->connection->executeStatement("
            INSERT INTO puzzle_difficulty (puzzle_id, difficulty_score, difficulty_tier, confidence, sample_size, indices_p25, indices_p75, sum_log_indices, censored_count, is_lower_bound, prior_log, blend_prior_log, computed_at)
            VALUES (
                :puzzleId, :score, :tier, :confidence, :sampleSize, :indicesP25, :indicesP75, :sumLogIndices, :censoredCount, :isLowerBound,
                -- A new row carries the puzzle's priors of the last fit (PredictionModelRecalculator::syncDifficultyPriors())
                (SELECT prior_log FROM difficulty_prior_puzzle WHERE puzzle_id = :puzzleId),
                (SELECT blend_prior_log FROM difficulty_prior_puzzle WHERE puzzle_id = :puzzleId),
                :now
            )
            ON CONFLICT (puzzle_id) DO UPDATE SET
                difficulty_score = EXCLUDED.difficulty_score,
                difficulty_tier = EXCLUDED.difficulty_tier,
                confidence = EXCLUDED.confidence,
                sample_size = EXCLUDED.sample_size,
                indices_p25 = EXCLUDED.indices_p25,
                indices_p75 = EXCLUDED.indices_p75,
                sum_log_indices = EXCLUDED.sum_log_indices,
                censored_count = EXCLUDED.censored_count,
                is_lower_bound = EXCLUDED.is_lower_bound,
                computed_at = EXCLUDED.computed_at
        ", [
            'puzzleId' => $puzzleId,
            'score' => $result['difficulty_score'],
            'tier' => $result['difficulty_tier']?->value,
            'confidence' => $result['confidence']->value,
            'sampleSize' => $result['sample_size'],
            'indicesP25' => $result['indices_p25'],
            'indicesP75' => $result['indices_p75'],
            'sumLogIndices' => $result['sum_log_indices'],
            'censoredCount' => $result['censored_count'],
            'isLowerBound' => $result['is_lower_bound'] ? 'true' : 'false',
            'now' => $now->format('Y-m-d H:i:s'),
        ]);
    }
}
