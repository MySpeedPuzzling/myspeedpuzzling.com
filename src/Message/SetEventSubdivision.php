<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The backfill sets the US state of one event or series (docs/features/us-states.md "Backfill") - only while it has
 * none and is still in the US.
 */
readonly final class SetEventSubdivision
{
    public function __construct(
        // 'competition' or 'series'
        public string $kind,
        public string $id,
        // ISO 3166-2 (`US-WI`)
        public string $subdivisionCode,
    ) {
    }
}
