<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CallMeasurementWarmth;

/**
 * The result of one measuring run, for the first time or again - then only what is new is taken over: null leaves what is
 * stored
 */
readonly final class SaveCallMeasurementResult
{
    public function __construct(
        public string $runId,
        public string $mode,
        public string $codec,
        public bool $detection,
        public DateTimeImmutable $startedAt,
        public int $durationSeconds,
        public string $text,
        public null|string $phoneName = null,
        public null|int $batteryBefore = null,
        public null|int $batteryAfter = null,
        public null|CallMeasurementWarmth $warmth = null,
    ) {
    }
}
