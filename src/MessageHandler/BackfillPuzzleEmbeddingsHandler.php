<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\BackfillPuzzleEmbeddings;
use SpeedPuzzling\Web\Message\SyncPuzzleEmbeddings;
use SpeedPuzzling\Web\Query\GetPuzzleEmbeddingsOutOfSync;
use SpeedPuzzling\Web\Value\ImageAnalyzer;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Runs outside a transaction (BackfillPuzzleEmbeddings is HandledOutsideTransaction): walks the work list of each
 * SigLIP 2 analyzer in puzzle id order (GetPuzzleEmbeddingsOutOfSync, keyset) and syncs each page by a
 * SyncPuzzleEmbeddings of its own. A run that stops midway keeps what it committed; the next run picks up the rest.
 *
 * Bulk, so read with a raw query; written through the entities in batches (no bulk SQL): every row goes through
 * Siglip2Embedding's checks, and an INSERT ... SELECT cannot decode base64 half floats.
 */
#[AsMessageHandler]
readonly final class BackfillPuzzleEmbeddingsHandler
{
    public const array ANALYZERS = [ImageAnalyzer::EmbedSiglip2, ImageAnalyzer::EmbedSiglip2Full];

    public function __construct(
        private GetPuzzleEmbeddingsOutOfSync $getPuzzleEmbeddingsOutOfSync,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return int puzzles synced (written, refreshed or their stale row deleted; a refused vector counts too)
     */
    public function __invoke(BackfillPuzzleEmbeddings $message): int
    {
        $synced = 0;

        foreach (self::ANALYZERS as $analyzer) {
            $after = null;

            do {
                $puzzleIds = $this->getPuzzleEmbeddingsOutOfSync->page($analyzer, $after, $message->batchSize);

                if ($puzzleIds === []) {
                    break;
                }

                $this->messageBus->dispatch(new SyncPuzzleEmbeddings($analyzer, $puzzleIds));
                $synced += count($puzzleIds);
                $after = $puzzleIds[array_key_last($puzzleIds)];
            } while (count($puzzleIds) === $message->batchSize);
        }

        $this->logger->info('Puzzle embeddings backfilled', ['puzzles' => $synced]);

        return $synced;
    }
}
