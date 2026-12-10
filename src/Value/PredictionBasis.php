<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a stored statistical prediction rested on, read from the shown model's side-by-side row
 * (GetPredictionBasis): all null when the time has no such row (a pending or older prediction).
 */
final readonly class PredictionBasis
{
    public function __construct(
        public null|int $modelVersion,
        public null|DifficultySource $difficultySource,
        public null|int $kIndices,
        public null|PaceSource $paceSource,
        // The puzzle's difficulty the prediction used (1.0 = an average puzzle of its size)
        public null|float $difficulty,
    ) {
    }

    public static function none(): self
    {
        return new self(null, null, null, null, null);
    }
}
