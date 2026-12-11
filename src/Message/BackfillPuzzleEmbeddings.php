<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Brings puzzle_embedding in step with the stored SigLIP 2 analyses (`myspeedpuzzling:backfill-puzzle-embeddings`):
 * the first fill after the table was created, and a repair any time later - idempotent, a run with nothing out of step
 * writes nothing.
 *
 * Outside a transaction (HandledOutsideTransaction): the handler only reads the work list and dispatches one
 * SyncPuzzleEmbeddings per batch - not routed, so handled at once, each batch committed on its own.
 */
readonly final class BackfillPuzzleEmbeddings implements HandledOutsideTransaction
{
    public const int DEFAULT_BATCH_SIZE = 500;

    public function __construct(
        public int $batchSize = self::DEFAULT_BATCH_SIZE,
    ) {
    }
}
