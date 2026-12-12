<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * The round's stopwatch as stored now (RoundStopwatchState): status null (never started) | scheduled | running |
 * stopped, read at as_of.
 */
final class ManagedStopwatchResponse
{
    public function __construct(
        public null|string $status,
        public null|string $startedAt,
        public null|string $stoppedAt,
        public int $minutesLimit,
        public string $asOf,
    ) {
    }
}
