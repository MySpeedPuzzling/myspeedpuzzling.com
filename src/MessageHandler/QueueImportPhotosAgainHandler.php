<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\FetchImportPhotos;
use SpeedPuzzling\Web\Message\QueueImportPhotosAgain;
use SpeedPuzzling\Web\Repository\DataImportRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class QueueImportPhotosAgainHandler
{
    public function __construct(
        private DataImportRepository $dataImportRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(QueueImportPhotosAgain $message): void
    {
        $import = $this->dataImportRepository->find($message->importId);

        if ($import === null) {
            return;
        }

        $import->photosAlive($this->clock->now());
        $this->messageBus->dispatch(new FetchImportPhotos($message->importId));
    }
}
