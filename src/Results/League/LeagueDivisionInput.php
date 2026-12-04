<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * A league division (shown as "division").
 */
readonly final class LeagueDivisionInput
{
    public function __construct(
        public string $id,
        public string $name,
    ) {
    }
}
