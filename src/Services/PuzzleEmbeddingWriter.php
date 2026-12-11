<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleEmbedding;
use SpeedPuzzling\Web\Entity\PuzzleImageAnalysis;
use SpeedPuzzling\Web\Exceptions\InvalidEmbeddingPayload;
use SpeedPuzzling\Web\Repository\PuzzleEmbeddingRepository;
use SpeedPuzzling\Web\Value\Siglip2Embedding;

/**
 * Keeps puzzle_embedding a mirror of the stored SigLIP 2 analyses (PuzzleEmbedding): called with an analysis just
 * stored (the intake handlers, after PuzzleImageAnalysisRecorder - same transaction) or one the backfill found out of
 * step. The analysis is the puzzle's one row for its analyzer, so "a newer analyzer version" and "a new picture" are
 * both just a newer analysis: the vector is replaced whole. An analysis whose vector cannot be stored (Siglip2Embedding
 * refuses it) leaves no row behind - the old vector would otherwise pass for the current one - and is logged as a
 * warning: the pipeline sent something we cannot read, a person should look.
 *
 * A re-push with the same version, picture and vector writes nothing (a vector read back from halfvec equals the
 * decoded one exactly - HalfvecDoctrineType).
 *
 * The writer does not check the picture is still the puzzle's current one: the intake stores only analyses of the
 * current picture, the backfill asks only for those, and every reader compares the fingerprint anyway.
 */
readonly final class PuzzleEmbeddingWriter
{
    public function __construct(
        private PuzzleEmbeddingRepository $puzzleEmbeddingRepository,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The puzzle's embedding of the analysis's analyzer after the sync - null when there is none (not an embedding
     * analyzer, or its vector refused).
     */
    public function syncFrom(PuzzleImageAnalysis $analysis, null|PuzzleEmbedding $stored): null|PuzzleEmbedding
    {
        if (!Siglip2Embedding::isEmbeddingAnalyzer($analysis->analyzer)) {
            return $stored;
        }

        try {
            $vector = Siglip2Embedding::fromAnalysisResult($analysis->result)->vector;
        } catch (InvalidEmbeddingPayload $exception) {
            $this->logger->warning('Puzzle embedding skipped: the stored analysis holds no usable vector', [
                'puzzle_id' => $analysis->puzzle->id->toString(),
                'analyzer' => $analysis->analyzer->value,
                'analyzer_version' => $analysis->analyzerVersion,
                'exception' => $exception,
            ]);

            if ($stored !== null) {
                $this->puzzleEmbeddingRepository->delete($stored);
            }

            return null;
        }

        // The same analysis pushed again: nothing to write. Compared with the vector too - a re-push of the same version
        // for the same picture may carry another vector (e.g. a moved artwork crop)
        if ($stored !== null && $stored->mirrors($analysis->analyzerVersion, $analysis->imageFingerprint) && $stored->embedding === $vector) {
            return $stored;
        }

        $now = $this->clock->now();

        if ($stored !== null) {
            $stored->replace(
                analyzerVersion: $analysis->analyzerVersion,
                imageFingerprint: $analysis->imageFingerprint,
                embedding: $vector,
                updatedAt: $now,
            );

            return $stored;
        }

        $embedding = new PuzzleEmbedding(
            id: Uuid::uuid7(),
            puzzle: $analysis->puzzle,
            analyzer: $analysis->analyzer,
            analyzerVersion: $analysis->analyzerVersion,
            imageFingerprint: $analysis->imageFingerprint,
            embedding: $vector,
            updatedAt: $now,
        );
        $this->puzzleEmbeddingRepository->save($embedding);

        return $embedding;
    }
}
