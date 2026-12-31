<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The words of a stopwatch's card in one language; %time% stands where a time belongs. Read by assets/live_card.js under
 * these names.
 */
readonly final class StopwatchCardWords
{
    public function __construct(
        public string $running,
        public string $stopped,
        public string $stoppedLine,
        public string $best,
        public string $bestLine,
        public string $open,
        public string $continue,
    ) {
    }
}
