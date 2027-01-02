<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class SharedStopwatchSavedResult
{
    public function __construct(
        // Null: whoever saved it does not show it yet
        public null|string $timeId,
    ) {
    }
}
