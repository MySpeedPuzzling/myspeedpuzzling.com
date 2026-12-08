<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Imagick;
use ImagickException;
use League\Flysystem\Filesystem;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\EventCommunityUploadsClosed;
use SpeedPuzzling\Web\Exceptions\EventPhotoLimitReached;
use SpeedPuzzling\Web\Exceptions\EventPhotoNotFound;
use SpeedPuzzling\Web\Exceptions\EventPhotoRejected;
use SpeedPuzzling\Web\Exceptions\EventPhotoRightsNotConfirmed;
use SpeedPuzzling\Web\Exceptions\EventPhotosNotManageable;
use SpeedPuzzling\Web\Exceptions\EventPhotoUploadNotFound;
use SpeedPuzzling\Web\Message\AddEventPhoto;
use SpeedPuzzling\Web\Message\RecordEventPhoto;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\EventPhotoRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosFeature;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosManagement;
use SpeedPuzzling\Web\Services\ImageMetadata;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Services\UploadedImageSummariser;
use SpeedPuzzling\Web\Value\EventPhotoKind;
use SpeedPuzzling\Web\Value\EventPhotoLimits;
use SpeedPuzzling\Web\Value\FinishedPuzzlePhoto;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Adds a photo uploaded in the background to an event (docs/features/galleries.md §4.2, §4.4) - outside any transaction
 * (AddEventPhoto is HandledOutsideTransaction: object storage is read and written here):
 *
 * 1. Validates before anything is read: the kind - Official = the team's (EventPhotosManagement); Community (E3) = any
 *    player while Community uploads are on (EVENT_COMMUNITY_UPLOADS) and the event is publicly visible, always open
 *    otherwise (Q 3: no closed state, no word about secret puzzles) -, then whether this photo was added already (the browser makes the photo's id once and sends it with every attach of it - a
 *    lost answer's Retry is answered "added", never added twice, also at the cap), the rights confirmation, the cap
 *    (Official: per event, Community: per player and event - a cheap count; RecordEventPhoto checks it again under the
 *    event's lock).
 * 2. Restores the upload for this player (PhotoStash::restore() - somebody else's token is not found) and checks it like
 *    every photo of the site (FinishedPuzzlePhoto::constraint()).
 * 3. **Always** converts it to a plain JPEG (ImageOptimizer::toJpeg(): the first frame, oriented, at most PHOTO_SIZE px,
 *    no metadata but the colour profile) - whatever came in: optimize() keeps a fitting multi-frame file (an MPO from a
 *    phone) and its metadata as it is, and the original on an ImagickException. Then the bytes to be stored are read
 *    again: one frame, nothing ImageMetadata::isCarriedBy() finds - else EventPhotoRejected, nothing stored.
 * 4. Writes the JPEG under the event's own directory (EventPhotoLimits, no player id in the path) and dispatches
 *    RecordEventPhoto; when that throws, the object it wrote is deleted again and the exception goes on.
 * 5. Lets the upload go (PhotoStash::discard()) - once added, refused for good (not an image, the cap, metadata) or
 *    not allowed. An upload that could not be stored (object storage down) stays, so trying again works; the stash
 *    expires on its own.
 *
 * What the photo carried (UploadedImageSummariser, read before the conversion - the browser's own reading when the
 * shrunk file has none) is kept on the row, never in the file.
 */
#[AsMessageHandler]
readonly final class AddEventPhotoHandler
{
    public const int PHOTO_SIZE = 2000;
    public const int PHOTO_QUALITY = 85;

    public function __construct(
        private CompetitionRepository $competitionRepository,
        private PlayerRepository $playerRepository,
        private EventPhotoRepository $eventPhotoRepository,
        private EventPhotosManagement $eventPhotosManagement,
        private EventPhotosFeature $eventPhotosFeature,
        private PhotoStash $photoStash,
        private ValidatorInterface $validator,
        private ImageOptimizer $imageOptimizer,
        private UploadedImageSummariser $uploadedImageSummariser,
        private Filesystem $filesystem,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws EventPhotosNotManageable not the event's team (Official)
     * @throws EventCommunityUploadsClosed Community uploads off, or the event not publicly visible (Community)
     * @throws EventPhotoRightsNotConfirmed
     * @throws EventPhotoLimitReached
     * @throws EventPhotoUploadNotFound
     * @throws EventPhotoRejected
     */
    public function __invoke(AddEventPhoto $message): void
    {
        $competition = $this->competitionRepository->get($message->competitionId);
        $player = $this->playerRepository->get($message->playerId);

        try {
            if ($message->kind === EventPhotoKind::Official) {
                $this->eventPhotosManagement->assertManages($player, $competition);
            } elseif ($this->eventPhotosFeature->areCommunityUploadsEnabled() === false || $competition->isPubliclyVisible() === false) {
                throw new EventCommunityUploadsClosed();
            }

            if ($this->isAddedAlready($message)) {
                // Sent again: the first attach stored it, its answer got lost on the way (a dropped connection) - added
                $this->photoStash->discard($message->stashToken, $message->playerId);

                return;
            }

            if ($message->rightsConfirmed === false) {
                throw new EventPhotoRightsNotConfirmed();
            }

            if ($this->isFull($message)) {
                throw new EventPhotoLimitReached();
            }
        } catch (EventPhotosNotManageable | EventCommunityUploadsClosed | EventPhotoLimitReached $refused) {
            // Nothing this upload can become - let it go (rights not confirmed: the player may tick and send it again)
            $this->photoStash->discard($message->stashToken, $message->playerId);

            throw $refused;
        }

        $upload = PhotoStash::isToken($message->stashToken)
            ? $this->photoStash->restore($message->stashToken, $message->playerId)
            : null;

        if ($upload === null) {
            throw new EventPhotoUploadNotFound();
        }

        if ($upload->isValid() === false || count($this->validator->validate($upload, FinishedPuzzlePhoto::constraint())) > 0) {
            $this->photoStash->discard($message->stashToken, $message->playerId);

            throw new EventPhotoRejected();
        }

        $uploadMetadata = UploadedImageMetadata::preferring($this->summarise($upload->getPathname()), $message->browserMetadata);

        try {
            $jpeg = $this->plainJpeg($upload->getPathname());
        } catch (EventPhotoRejected $rejected) {
            $this->photoStash->discard($message->stashToken, $message->playerId);

            throw $rejected;
        }

        $path = $message->kind === EventPhotoKind::Official
            ? EventPhotoLimits::pathForOfficial($message->competitionId)
            : EventPhotoLimits::pathForCommunity($message->competitionId);
        $this->filesystem->write($path, $jpeg, ['mimetype' => 'image/jpeg']);

        try {
            $this->messageBus->dispatch(new RecordEventPhoto(
                photoId: $message->photoId,
                competitionId: $message->competitionId,
                playerId: $message->playerId,
                kind: $message->kind,
                path: $path,
                uploadMetadata: $uploadMetadata,
                rightsConfirmedAt: $this->clock->now(),
            ));
        } catch (\Throwable $notRecorded) {
            $this->deleteObject($path);

            if ($notRecorded instanceof EventPhotoLimitReached || $notRecorded instanceof EventCommunityUploadsClosed) {
                $this->photoStash->discard($message->stashToken, $message->playerId);
            }

            throw $notRecorded;
        }

        $this->photoStash->discard($message->stashToken, $message->playerId);
    }

    /**
     * The cap, counted cheaply before the work: Official per event, Community per player and event - every stored row
     */
    private function isFull(AddEventPhoto $message): bool
    {
        if ($message->kind === EventPhotoKind::Official) {
            return $this->eventPhotoRepository->countOfKind($message->competitionId, $message->kind) >= EventPhotoLimits::OFFICIAL_PER_EVENT;
        }

        return $this->eventPhotoRepository->countCommunityFrom($message->competitionId, $message->playerId) >= EventPhotoLimits::COMMUNITY_PER_PLAYER_PER_EVENT;
    }

    /**
     * The JPEG that is stored - checked once more on its own bytes: one frame, no metadata but the colour profile
     *
     * @throws EventPhotoRejected
     */
    private function plainJpeg(string $file): string
    {
        try {
            $jpeg = $this->imageOptimizer->toJpeg($file, self::PHOTO_SIZE, self::PHOTO_QUALITY);
        } catch (ImagickException $exception) {
            throw new EventPhotoRejected(previous: $exception);
        }

        if ($jpeg === '') {
            throw new EventPhotoRejected();
        }

        $check = tempnam(sys_get_temp_dir(), 'event-photo-');

        if ($check === false) {
            throw new EventPhotoRejected();
        }

        try {
            file_put_contents($check, $jpeg);
            $imagick = new Imagick($check);

            try {
                $plain = $imagick->getNumberImages() === 1
                    && strtoupper($imagick->getImageFormat()) === 'JPEG'
                    && ImageMetadata::isCarriedBy($imagick, $check) === false;
            } finally {
                $imagick->clear();
                $imagick->destroy();
            }
        } catch (ImagickException $exception) {
            throw new EventPhotoRejected(previous: $exception);
        } finally {
            @unlink($check);
        }

        if ($plain === false) {
            throw new EventPhotoRejected();
        }

        return $jpeg;
    }

    /**
     * The photo's id is the browser's (AttachEventPhotoController): a row with it is this very photo, added by an earlier
     * attach of it - when it is this event's, of this kind, by this player. Any other row with that id was never sent
     * by our script (a forged request): refused, never written over.
     *
     * @throws EventPhotoUploadNotFound
     */
    private function isAddedAlready(AddEventPhoto $message): bool
    {
        try {
            $photo = $this->eventPhotoRepository->get($message->photoId);
        } catch (EventPhotoNotFound) {
            return false;
        }

        $uploader = $photo->kind === EventPhotoKind::Official ? $photo->officialUploader : $photo->communityUploader;

        if (
            $photo->kind === $message->kind
            && strtolower($photo->competition->id->toString()) === strtolower($message->competitionId)
            && $uploader !== null
            && strtolower($uploader->id->toString()) === strtolower($message->playerId)
        ) {
            return true;
        }

        $this->photoStash->discard($message->stashToken, $message->playerId);

        throw new EventPhotoUploadNotFound();
    }

    private function summarise(string $file): null|UploadedImageMetadata
    {
        try {
            return $this->uploadedImageSummariser->summarise($file);
        } catch (\Throwable $exception) {
            // Nothing is recorded then - the photo itself carries on
            $this->logger->info('Could not read the metadata summary of an event photo', [
                'exception' => $exception,
            ]);

            return null;
        }
    }

    private function deleteObject(string $path): void
    {
        try {
            $this->filesystem->delete($path);
        } catch (\Throwable $exception) {
            // The daily prune takes an object no row references (PruneEventPhotoFilesHandler)
            $this->logger->info('An event photo that was not recorded could not be deleted - the daily prune takes it', [
                'path' => $path,
                'exception' => $exception,
            ]);
        }
    }
}
