<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\RequiresFreshEntityManagerState;
use SpeedPuzzling\Web\Value\ImageAnalyzer;

/**
 * One batch of the embeddings backfill (BackfillPuzzleEmbeddings): for each listed puzzle, its puzzle_embedding row of
 * the analyzer becomes the mirror of its current analysis, or goes when there is none. Its own transaction; the entity
 * manager starts empty (RequiresFreshEntityManagerState - the backfill runs outside a transaction, so the middleware
 * clears it), so a run over ~100k rows never holds more than one batch of entities.
 */
readonly final class SyncPuzzleEmbeddings implements RequiresFreshEntityManagerState
{
    /**
     * @param list<string> $puzzleIds
     */
    public function __construct(
        public ImageAnalyzer $analyzer,
        public array $puzzleIds,
    ) {
    }
}
