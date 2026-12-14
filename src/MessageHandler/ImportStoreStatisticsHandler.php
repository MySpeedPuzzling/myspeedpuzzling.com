<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Message\ImportStoreStatistics;
use SpeedPuzzling\Web\Message\RecordStoreStatistics;
use SpeedPuzzling\Web\Services\AppAnalytics\AppStoreReports;
use SpeedPuzzling\Web\Services\AppAnalytics\GooglePlayReports;
use SpeedPuzzling\Web\Value\ClientDevice;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * One store's trouble never costs the other's numbers; the next day's run reads the missed days again.
 */
#[AsMessageHandler]
readonly final class ImportStoreStatisticsHandler
{
    public function __construct(
        private AppStoreReports $appStoreReports,
        private GooglePlayReports $googlePlayReports,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, null|int> ClientDevice value => numbers read, null = this store is not configured
     */
    public function __invoke(ImportStoreStatistics $message): array
    {
        $from = $this->clock->now()->modify(sprintf('-%d days', $message->days));
        $read = [];

        foreach ([ClientDevice::IosApp->value => $this->appStoreReports, ClientDevice::AndroidApp->value => $this->googlePlayReports] as $app => $reports) {
            $read[$app] = null;

            if ($reports->isConfigured() === false) {
                continue;
            }

            try {
                $statistics = $reports->since($from);
            } catch (StoreApiUnavailable $exception) {
                $read[$app] = 0;
                $this->logger->warning('The daily store statistics could not be read', ['exception' => $exception, 'app' => $app]);

                continue;
            }

            if ($statistics !== []) {
                $this->messageBus->dispatch(new RecordStoreStatistics($statistics));
            }

            $read[$app] = count($statistics);
        }

        return $read;
    }
}
