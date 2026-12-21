<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Imagick;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CopyPhotoLimitReached;
use SpeedPuzzling\Web\Exceptions\CopyPhotoUnreadable;
use SpeedPuzzling\Web\Message\AddCopyPhoto;
use SpeedPuzzling\Web\Message\AddPhotoToResult;
use SpeedPuzzling\Web\Message\FetchImportPhotos;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Message\RecordImportRowPhoto;
use SpeedPuzzling\Web\Message\SettleImportPhotos;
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
 * Every photo goes the way of one added by hand (AddPhotoToResult, or AddCopyPhoto for a puzzle the player only owns):
 * checked, scaled, every metadata tag removed, and private. Where a photo is already, nothing is brought. Nobody is told
 * anything; the achievements of the results' people are looked at once, at the end - not once per photo.
 *
 * A row is marked before its photo is fetched. Found marked by a later turn, its turn died with it (a picture too large for
 * the worker): it is given up, never tried first again and again.
 *
 * What is logged names ids and an exception's class only: a photo's link is the key to it.
 */
#[AsMessageHandler]
readonly final class FetchImportPhotosHandler
{
    private const int PHOTOS_PER_TURN = 20;

    /** ImageMagick works on the disk beyond it: the worker's container has 768 MB for everything */
    private const int PICTURE_MEMORY_BYTES = 256 * 1024 * 1024;

    public function __construct(
        private DataImportRepository $dataImportRepository,
        private DataImportRowRepository $rowRepository,
        private ImportPhotoFile $photoFile,
        private MessageBusInterface $messageBus,
        private EntityManagerInterface $entityManager,
        private ManagerRegistry $managerRegistry,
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

        // One turn of an import at a time (the message's lock): a row still marked is of a turn that never ended
        foreach ($this->rowRepository->withPhotoState($import, ImportRowPhoto::Trying) as $left) {
            $this->messageBus->dispatch(new RecordImportRowPhoto($left->id->toString(), ImportRowPhoto::Failed));
        }

        $startedAt = hrtime(true);
        $memoryLimit = Imagick::getResourceLimit(Imagick::RESOURCETYPE_MEMORY);
        Imagick::setResourceLimit(Imagick::RESOURCETYPE_MEMORY, self::PICTURE_MEMORY_BYTES);

        try {
            for ($photos = 0; $photos < self::PHOTOS_PER_TURN; $photos++) {
                $row = $this->rowRepository->nextPhotoToBring($message->importId);

                if ($row === null) {
                    $this->finish($message->importId);

                    return;
                }

                $this->messageBus->dispatch(new RecordImportRowPhoto($row['rowId'], ImportRowPhoto::Trying));
                $this->messageBus->dispatch(new RecordImportRowPhoto($row['rowId'], $this->bring($row, $playerId)));

                if ((hrtime(true) - $startedAt) / 1e9 >= DataImportLimits::SECONDS_PER_TURN) {
                    break;
                }
            }
        } finally {
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_MEMORY, $memoryLimit);
        }

        $this->messageBus->dispatch(new FetchImportPhotos($message->importId));
    }

    private function finish(string $importId): void
    {
        $this->messageBus->dispatch(new SettleImportPhotos($importId));

        foreach ($this->rowRepository->peopleOfPhotosBrought($importId) as $memberId) {
            $this->messageBus->dispatch(new RecalculateBadgesForPlayer($memberId));
        }
    }

    /**
     * @param array{rowId: string, link: string, solvingTimeId: null|string, collectionItemId: null|string, hasPhoto: bool} $row
     */
    private function bring(#[\SensitiveParameter] array $row, string $playerId): ImportRowPhoto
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

            // Not a picture at all (a page that says so): nothing a second try could change
            if (@getimagesize($localPath) === false) {
                return ImportRowPhoto::Gone;
            }

            return $this->put(new UploadedFile($localPath, 'photo', test: true), $photo->token(), $row['solvingTimeId'], $row['collectionItemId'], $playerId);
        } catch (\Throwable $e) {
            // A failed flush leaves it closed - the next row, and the note of what came of this one, need it open
            if ($this->entityManager->isOpen()) {
                $this->entityManager->clear();
            } else {
                $this->managerRegistry->resetManager();
            }

            $this->logger->warning('A photo of an import could not be stored', [
                'import_row_id' => $row['rowId'],
                'solving_time_id' => $row['solvingTimeId'],
                'collection_item_id' => $row['collectionItemId'],
                'failure' => ($e->getPrevious() ?? $e)::class,
            ]);

            return ImportRowPhoto::Failed;
        } finally {
            @unlink($localPath);
        }
    }

    private function put(UploadedFile $file, string $token, null|string $solvingTimeId, null|string $collectionItemId, string $playerId): ImportRowPhoto
    {
        if ($solvingTimeId === null) {
            assert($collectionItemId !== null);

            try {
                $this->messageBus->dispatch(new AddCopyPhoto(Uuid::uuid7(), $collectionItemId, $playerId, $file, onlyWithoutPhoto: true));
            } catch (CopyPhotoLimitReached) {
                return ImportRowPhoto::HasPhoto;
            } catch (CopyPhotoUnreadable) {
                return ImportRowPhoto::Gone;
            }

            return ImportRowPhoto::Added;
        }

        $added = $this->messageBus->dispatch(new AddPhotoToResult(
            solvingTimeId: $solvingTimeId,
            playerId: $playerId,
            photo: $file,
            token: $token,
            achievementsLater: true,
            onlyWithoutPhoto: true,
        ))->last(HandledStamp::class)?->getResult() === true;

        // Refused: no picture the site takes - or the player was faster and put one there themselves
        return $added ? ImportRowPhoto::Added : ($this->rowRepository->resultHasPhoto($solvingTimeId) ? ImportRowPhoto::HasPhoto : ImportRowPhoto::Gone);
    }
}
