<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\AddPhotoToResult;
use SpeedPuzzling\Web\Message\FetchImportPhotos;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Message\RecordImportRowPhoto;
use SpeedPuzzling\Web\Repository\DataImportRepository;
use SpeedPuzzling\Web\Repository\DataImportRowRepository;
use SpeedPuzzling\Web\Services\DataImport\ImportPhotoFile;
use SpeedPuzzling\Web\Value\DataImport\ImportRowPhoto;
use SpeedPuzzling\Web\Value\DataImport\PuzzleTrackerPhoto;
use SpeedPuzzling\Web\Value\DataImportLimits;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Every photo goes the way of a photo added by hand (AddPhotoToResult: checked, scaled, every metadata tag removed) and
 * stays the player's own until they show it. A result that has a photo is left alone. Nobody is told anything; the
 * achievements of the results' people are looked at once, at the end - not once per photo.
 *
 * What is logged names ids and an exception's class only: a photo's link is the key to it.
 */
#[AsMessageHandler]
readonly final class FetchImportPhotosHandler
{
    private const int PHOTOS_PER_TURN = 20;

    public function __construct(
        private DataImportRepository $dataImportRepository,
        private DataImportRowRepository $rowRepository,
        private ImportPhotoFile $photoFile,
        private MessageBusInterface $messageBus,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(FetchImportPhotos $message): void
    {
        $import = $this->dataImportRepository->find($message->importId);

        if ($import === null || $import->photosAskedForAt === null || $import->discardedAt !== null) {
            return;
        }

        $playerId = $import->player->id->toString();
        $rows = $this->rowRepository->photosToBring($message->importId, self::PHOTOS_PER_TURN);

        if ($rows === []) {
            return;
        }

        $startedAt = hrtime(true);

        foreach ($rows as $row) {
            $this->messageBus->dispatch(new RecordImportRowPhoto($row['rowId'], $this->bring($row, $playerId)));

            if ((hrtime(true) - $startedAt) / 1e9 >= DataImportLimits::SECONDS_PER_TURN) {
                break;
            }
        }

        if ($this->rowRepository->photosToBring($message->importId, 1) !== []) {
            $this->messageBus->dispatch(new FetchImportPhotos($message->importId));

            return;
        }

        foreach ($this->rowRepository->peopleOfPhotosBrought($message->importId) as $memberId) {
            $this->messageBus->dispatch(new RecalculateBadgesForPlayer($memberId));
        }
    }

    /**
     * @param array{rowId: string, link: string, solvingTimeId: string, hasPhoto: bool} $row
     */
    private function bring(array $row, string $playerId): ImportRowPhoto
    {
        if ($row['hasPhoto']) {
            return ImportRowPhoto::HasPhoto;
        }

        $photo = PuzzleTrackerPhoto::tryFrom($row['link']);

        if ($photo === null) {
            return ImportRowPhoto::Gone;
        }

        $localPath = tempnam(sys_get_temp_dir(), 'import-photo-');

        if ($localPath === false) {
            return ImportRowPhoto::Failed;
        }

        try {
            $notFetched = $this->photoFile->fetchTo($photo, $localPath);

            if ($notFetched !== null) {
                return $notFetched;
            }

            $added = $this->messageBus->dispatch(new AddPhotoToResult(
                solvingTimeId: $row['solvingTimeId'],
                playerId: $playerId,
                photo: new UploadedFile($localPath, 'photo', test: true),
                token: $photo->token(),
                achievementsLater: true,
            ))->last(HandledStamp::class)?->getResult() === true;

            return $added ? ImportRowPhoto::Added : ImportRowPhoto::Gone;
        } catch (\Throwable $e) {
            $this->entityManager->clear();
            $this->logger->warning('A photo of an import could not be put on its result', [
                'import_row_id' => $row['rowId'],
                'solving_time_id' => $row['solvingTimeId'],
                'failure' => ($e->getPrevious() ?? $e)::class,
            ]);

            return ImportRowPhoto::Failed;
        } finally {
            @unlink($localPath);
        }
    }
}
