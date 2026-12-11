<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A puzzle whose picture is near another one's (GetNearestPuzzleEmbeddings): the cosine distance of their SigLIP 2
 * artwork embeddings, 0 = the same direction, 2 = opposite.
 */
readonly final class NearestPuzzleEmbedding
{
    public function __construct(
        public string $puzzleId,
        public float $distance,
    ) {
    }
}
