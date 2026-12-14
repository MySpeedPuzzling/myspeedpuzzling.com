<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\RecordStoreStatistics;
use SpeedPuzzling\Web\Repository\AppMetricDayRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RecordStoreStatisticsHandler
{
    public function __construct(
        private AppMetricDayRepository $appMetricDayRepository,
    ) {
    }

    public function __invoke(RecordStoreStatistics $message): void
    {
        $this->appMetricDayRepository->replace($message->statistics);
    }
}
