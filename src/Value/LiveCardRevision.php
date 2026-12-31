<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * `rev` of a stopwatch's card: to the apps only a number that never falls. The same formula as revisionOf() of
 * assets/live_card.js, the two are held together by tests/fixtures/live-card-cases.json
 */
final readonly class LiveCardRevision
{
    public static function ofStopwatch(int $laps, bool $isRunning): int
    {
        return $laps * 2 + ($isRunning ? 0 : 1);
    }
}
