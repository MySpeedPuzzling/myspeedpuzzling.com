<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;

/**
 * The pair/team model on time splits (Group\GroupPredictionEvaluator) - read only:
 * `myspeedpuzzling:evaluate-group-predictions --fit-before=`. One load of every result, then per cut every variant.
 */
readonly final class EvaluateGroupPredictions
{
    /**
     * @param list<DateTimeImmutable> $fitBefore the cuts
     * @param list<string> $off parts switched off in every variant but v1 (Value\GroupModelParameters::PARTS)
     * @param list<string> $variants GroupPredictionEvaluator::variant() specs
     * @param bool $live compare with the stored live rows of the v1 model (predictor `group`, version 1) on the same results
     */
    public function __construct(
        public array $fitBefore,
        public null|DateTimeImmutable $until = null,
        public array $off = [],
        public array $variants = ['shipped'],
        public bool $live = false,
    ) {
    }
}
