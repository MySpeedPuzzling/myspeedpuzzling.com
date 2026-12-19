<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * One division's own scoring params (points per division): the division's name and the scoring mode's params for it,
 * named as in `rules.scoring.params` (snake_case, always an object).
 */
final class LeagueDivisionScoringResponse
{
    /**
     * @param \ArrayObject<string, mixed> $params
     */
    public function __construct(
        public string $division,
        public \ArrayObject $params,
    ) {
    }
}
