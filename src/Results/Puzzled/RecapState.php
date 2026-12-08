<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

use DateTimeImmutable;

/**
 * When and by which version of the code a stored "Puzzled" recap or community snapshot was computed - all
 * RecapFreshness needs, read without the entity (an entity loaded earlier in the request would answer from memory).
 */
readonly final class RecapState
{
    public function __construct(
        public int $factsVersion,
        public DateTimeImmutable $computedAt,
    ) {
    }
}
