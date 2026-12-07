<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\Filesystem;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\ResultPhoto;
use SpeedPuzzling\Web\Exceptions\CanNotModifyOtherPlayersTime;
use SpeedPuzzling\Web\Message\ArrangeResultPhotos;
use SpeedPuzzling\Web\Message\StoreResultPhotos;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\ResultPhotoRepository;
use SpeedPuzzling\Web\Results\ResultPhotosOutcome;
use SpeedPuzzling\Web\Services\DeleteUnreferencedStoredFiles;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Value\FinishedPuzzlePhoto;
use SpeedPuzzling\Web\Value\ResultPhotoRef;
use SpeedPuzzling\Web\Value\ResultPhotoRefKind;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * docs/features/result-photos.md §3 - see StoreResultPhotos. Reads and stores objects only; every row is written by
 * ArrangeResultPhotos (this handler changes no entity it loaded).
 *
 * A photo uploaded in the background passes exactly what the cover passes in the form: the form's own constraint
 * (FinishedPuzzlePhoto - a real picture of an allowed type and size; a presigned upload could carry anything), then
 * ImageOptimizer (scaled to 2000 px, every metadata tag but the colour profile gone - never GPS or serials), and the same
 * privacy-safe summary is kept with it (UploadedImageMetadata::preferring() the browser's reading of a photo it shrank).
 * One that cannot be kept is counted and left out - the others are saved.
 */
#[AsMessageHandler]
readonly final class StoreResultPhotosHandler
{
    public function __construct(
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private PlayerRepository $playerRepository,
        private ResultPhotoRepository $resultPhotoRepository,
        private PhotoStash $photoStash,
        private ImageOptimizer $imageOptimizer,
        private Filesystem $filesystem,
        private ValidatorInterface $validator,
        private MessageBusInterface $messageBus,
        private DeleteUnreferencedStoredFiles $deleteUnreferencedStoredFiles,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(StoreResultPhotos $message): ResultPhotosOutcome
    {
        $solvingTime = $this->puzzleSolvingTimeRepository->get($message->solvingTimeId);
        $player = $this->playerRepository->get($message->playerId);

        if ($solvingTime->canBeModifiedBy($player) === false) {
            throw new CanNotModifyOtherPlayersTime();
        }

        // What the result holds now: path => its upload summary
        /** @var array<string, null|array<mixed>> $known */
        $known = [];
        $cover = $solvingTime->finishedPuzzlePhoto;

        if ($cover !== null) {
            $known[$cover] = $solvingTime->finishedPuzzlePhotoUploadMetadata;
        }

        foreach ($this->resultPhotoRepository->ofSolvingTime($solvingTime) as $photo) {
            $known[$photo->path] ??= $photo->uploadMetadata;
        }

        $photos = [];
        $notSaved = 0;
        $startedAt = hrtime(true);
        $storedNew = 0;
        $outOfTime = 0;

        foreach ($message->refs as $index => $refString) {
            $ref = ResultPhotoRef::tryFrom($refString);

            if ($ref === null) {
                continue;
            }

            $photo = match ($ref->kind) {
                // The cover the form's own handler just stored - none when the form saved without it
                ResultPhotoRefKind::Form => $index === 0 && $cover !== null ? ['path' => $cover, 'metadata' => $known[$cover]] : null,
                ResultPhotoRefKind::Stored => $this->storedPhoto((string) $ref->value, $known, $message->coverBefore),
                ResultPhotoRefKind::Upload => $this->uploadedPhoto(
                    $solvingTime,
                    (string) $ref->value,
                    $message->playerId,
                    $known,
                    // The first new photo always; the next ones while the time budget lasts (slow object storage)
                    mayStoreNew: $storedNew === 0 || (hrtime(true) - $startedAt) / 1e9 < $message->timeBudgetSeconds,
                    storedNew: $storedNew,
                    outOfTime: $outOfTime,
                ),
            };

            if ($photo === null) {
                // A photo of the result that is no longer there (removed in another tab) is not the player's loss
                if ($ref->kind === ResultPhotoRefKind::Upload) {
                    $notSaved++;
                }

                continue;
            }

            $photos[$photo['path']] ??= $photo;
        }

        if ($outOfTime > 0) {
            $this->logger->warning('Photos of a result were left out - storing them took longer than the save may wait', [
                'solving_time_id' => $message->solvingTimeId,
                'left_out' => $outOfTime,
                'seconds' => round((hrtime(true) - $startedAt) / 1e9, 1),
            ]);
        }

        $photos = array_slice(array_values($photos), 0, ResultPhoto::MAX_PHOTOS);

        $envelope = $this->messageBus->dispatch(new ArrangeResultPhotos(
            solvingTimeId: $message->solvingTimeId,
            playerId: $message->playerId,
            photos: $photos,
        ));

        /** @var list<string> $removed */
        $removed = $envelope->last(HandledStamp::class)?->getResult() ?? [];

        // Committed: photos the player took off the result go from storage too (unless something still shows them)
        ($this->deleteUnreferencedStoredFiles)($removed);

        return new ResultPhotosOutcome($notSaved);
    }

    /**
     * @param array<string, null|array<mixed>> $known
     * @param null|array{path: string, metadata: null|array<mixed>} $coverBefore
     * @return null|array{path: string, metadata: null|array<mixed>}
     */
    private function storedPhoto(string $path, array $known, null|array $coverBefore): null|array
    {
        if (array_key_exists($path, $known)) {
            return ['path' => $path, 'metadata' => $known[$path]];
        }

        // The edit form's earlier cover, replaced by the photo the form carried - kept as another photo
        if ($coverBefore !== null && $coverBefore['path'] === $path) {
            return $coverBefore;
        }

        return null;
    }

    /**
     * @param array<string, null|array<mixed>> $known
     * @param bool $mayStoreNew false once the time budget is spent - only a photo stored before is taken then
     * @param int $storedNew counts the photos this call read, stripped and stored
     * @param int $outOfTime counts the photos left out for the time budget
     * @return null|array{path: string, metadata: null|array<mixed>}
     */
    private function uploadedPhoto(
        PuzzleSolvingTime $solvingTime,
        string $token,
        string $playerId,
        array $known,
        bool $mayStoreNew,
        int &$storedNew,
        int &$outOfTime,
    ): null|array {
        $base = sprintf('players/%s/%s-%s', $solvingTime->tracker()->id->toString(), $solvingTime->id->toString(), $token);

        // Stored by an earlier send of the same form (the automatic resend) - as the cover or as another photo
        foreach ($known as $path => $metadata) {
            if (str_starts_with($path, $base . '.')) {
                return ['path' => $path, 'metadata' => $metadata];
            }
        }

        if ($mayStoreNew === false) {
            $outOfTime++;

            return null;
        }

        $storedNew++;

        $file = $this->photoStash->restore($token, $playerId);

        if ($file === null) {
            $this->logger->info('A result photo uploaded in the background could not be read back', [
                'solving_time_id' => $solvingTime->id->toString(),
            ]);

            return null;
        }

        if (count($this->validator->validate($file, FinishedPuzzlePhoto::constraint())) > 0) {
            $this->logger->info('A result photo uploaded in the background is no picture the form would take', [
                'solving_time_id' => $solvingTime->id->toString(),
                'mime' => $file->getMimeType(),
            ]);

            return null;
        }

        try {
            $extension = $file->guessExtension() ?? 'jpg';
            $metadata = UploadedImageMetadata::preferring(
                $this->imageOptimizer->optimize($file->getPathname()),
                $this->photoStash->browserMetadata($token, $playerId),
            );

            $path = $base . '.' . $extension;
            $stream = fopen($file->getPathname(), 'rb');

            if ($stream === false) {
                return null;
            }

            try {
                $this->filesystem->writeStream($path, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('A result photo could not be stored', [
                'solving_time_id' => $solvingTime->id->toString(),
                'exception' => $e,
            ]);

            return null;
        }

        return ['path' => $path, 'metadata' => $metadata?->toArray()];
    }
}
