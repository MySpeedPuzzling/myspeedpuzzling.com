<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\SyncPuzzleEmbeddings;
use SpeedPuzzling\Web\Repository\PuzzleEmbeddingRepository;
use SpeedPuzzling\Web\Repository\PuzzleImageAnalysisRepository;
use SpeedPuzzling\Web\Services\PuzzleEmbeddingWriter;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One batch of the backfill: the analyses (with their puzzles) and the embeddings of the batch in two statements, then
 * per puzzle - an analysis of the picture the puzzle has now → PuzzleEmbeddingWriter (creates or replaces the row,
 * nothing when it already mirrors it); none → the embedding row is deleted (it describes an older picture).
 */
#[AsMessageHandler]
readonly final class SyncPuzzleEmbeddingsHandler
{
    public function __construct(
        private PuzzleImageAnalysisRepository $puzzleImageAnalysisRepository,
        private PuzzleEmbeddingRepository $puzzleEmbeddingRepository,
        private PuzzleEmbeddingWriter $puzzleEmbeddingWriter,
    ) {
    }

    public function __invoke(SyncPuzzleEmbeddings $message): void
    {
        $analyses = [];

        foreach ($this->puzzleImageAnalysisRepository->findForPuzzlesOfAnalyzer($message->puzzleIds, $message->analyzer) as $analysis) {
            $puzzle = $analysis->puzzle;

            if ($puzzle->image !== null && PuzzleImageFingerprint::of($puzzle->image) === $analysis->imageFingerprint) {
                $analyses[$puzzle->id->toString()] = $analysis;
            }
        }

        $embeddings = $this->puzzleEmbeddingRepository->findForPuzzles($message->puzzleIds, $message->analyzer);

        foreach ($message->puzzleIds as $puzzleId) {
            $puzzleId = strtolower($puzzleId);
            $embedding = $embeddings[PuzzleEmbeddingRepository::key($puzzleId, $message->analyzer)] ?? null;
            $analysis = $analyses[$puzzleId] ?? null;

            if ($analysis !== null) {
                $this->puzzleEmbeddingWriter->syncFrom($analysis, $embedding);
            } elseif ($embedding !== null) {
                $this->puzzleEmbeddingRepository->delete($embedding);
            }
        }
    }
}
