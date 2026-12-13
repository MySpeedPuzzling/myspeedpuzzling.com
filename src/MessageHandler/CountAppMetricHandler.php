<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\CountAppMetric;
use SpeedPuzzling\Web\Repository\AppMetricDayRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class CountAppMetricHandler
{
    public function __construct(
        private AppMetricDayRepository $appMetricDayRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(CountAppMetric $message): void
    {
        $this->appMetricDayRepository->increment($this->clock->now(), $message->metric, $message->device, $message->segment);
    }
}
