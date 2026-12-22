<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\DataImportNotFound;
use SpeedPuzzling\Web\Message\BringImportPhotos;
use SpeedPuzzling\Web\Message\FetchImportPhotos;
use SpeedPuzzling\Web\Repository\DataImportRepository;
use SpeedPuzzling\Web\Repository\DataImportRowRepository;
use SpeedPuzzling\Web\Value\DataImport\ImportRowPhoto;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class BringImportPhotosHandler
{
    public function __construct(
        private DataImportRepository $dataImportRepository,
        private DataImportRowRepository $rowRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws DataImportNotFound
     */
    public function __invoke(BringImportPhotos $message): void
    {
        $import = $this->dataImportRepository->getOwnedBy($message->importId, $message->playerId);

        $import->photosAskedFor($this->clock->now());

        foreach ($this->rowRepository->withPhotoState($import, ImportRowPhoto::Failed) as $row) {
            $row->photoTriedAgain();
        }

        $this->messageBus->dispatch(new FetchImportPhotos($message->importId));
    }
}
