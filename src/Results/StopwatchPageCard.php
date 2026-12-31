<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class StopwatchPageCard
{
    /**
     * @param array<string, StopwatchCardFacts> $facts by the stopwatch's id, '' = the one that starts on this page
     */
    public function __construct(
        public bool $isShown,
        public array $facts,
        public int $serverNowMs,
    ) {
    }
}
