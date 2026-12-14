<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\AppMetric;
use SpeedPuzzling\Web\Value\ClientDevice;

/**
 * One more today (AppMetricDay). Dispatched by AppMetricSubscriber after the response is sent.
 */
readonly final class CountAppMetric
{
    public function __construct(
        public AppMetric $metric,
        public ClientDevice $device,
        public string $segment = '',
    ) {
    }
}
