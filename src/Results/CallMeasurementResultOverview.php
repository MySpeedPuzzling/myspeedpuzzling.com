<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CallMeasurementWarmth;

readonly final class CallMeasurementResultOverview
{
    public function __construct(
        public string $runId,
        public null|string $phoneName,
        public string $mode,
        public string $codec,
        public bool $detection,
        public DateTimeImmutable $startedAt,
        public int $durationSeconds,
        public null|int $batteryBefore,
        public null|int $batteryAfter,
        public null|CallMeasurementWarmth $warmth,
        public string $text,
    ) {
    }
}
