<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

/**
 * Who may prepare a stopwatch for several people and add somebody to one (docs/features/feature_flags.md "STOPWATCH_TOGETHER").
 * Whatever it says, a list that exists is shown, and people can be taken off it
 */
readonly final class StopwatchTogether
{
    public function __construct(
        private ListWindow $listWindow,
        private string $stopwatchTogetherAudience,
    ) {
    }

    public function isOn(): bool
    {
        return $this->listWindow->isOpenFor($this->stopwatchTogetherAudience);
    }
}
