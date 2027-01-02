<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class StopwatchPageCard
{
    /**
     * @param array<string, StopwatchCardFacts> $facts by the stopwatch's id, '' = the one that starts on this page
     * @param list<string> $withoutCard the ids of those that may have none (StopwatchCardAccess::mayHaveCard()): one that stands there ends
     */
    public function __construct(
        public bool $isShown,
        public array $facts,
        public int $serverNowMs,
        public array $withoutCard = [],
    ) {
    }
}
