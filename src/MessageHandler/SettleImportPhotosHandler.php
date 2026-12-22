<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\SettleImportPhotos;
use SpeedPuzzling\Web\Repository\DataImportRepository;
use SpeedPuzzling\Web\Repository\DataImportRowRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SettleImportPhotosHandler
{
    public function __construct(
        private DataImportRepository $dataImportRepository,
        private DataImportRowRepository $rowRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SettleImportPhotos $message): void
    {
        // Asked again here: a result may have come meanwhile
        if ($this->rowRepository->nextPhotoToBring($message->importId) === null) {
            $this->dataImportRepository->find($message->importId)?->photosSettled($this->clock->now());
        }
    }
}
