<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\CopyPhotos;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Exceptions\CopyPhotoLimitReached;
use SpeedPuzzling\Web\Exceptions\CopyPhotoUnreadable;
use SpeedPuzzling\Web\Exceptions\NotPossibleOnThisList;
use SpeedPuzzling\Web\Message\AddCopyPhoto;
use SpeedPuzzling\Web\Value\FinishedPuzzlePhoto;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The one way a photo of a copy is added from a request - a background upload restored by its token
 * (AttachCopyPhotoController) and a file sent by a form without JavaScript (UploadCopyPhotoController) alike: the file
 * is checked like every photo of the site (an image of an allowed type, at most PhotoUploadLimits::MAX_PHOTO_BYTES -
 * the finish photo's rule), then AddCopyPhoto. Answers null when it was added, else the refusal's translation key.
 * Somebody else's item is "not found" (404) - it bubbles.
 */
readonly final class CopyPhotoAttacher
{
    public const string REFUSED_LIMIT = 'copy_photos.error.limit';
    public const string REFUSED_UNREADABLE = 'copy_photos.error.unreadable';
    public const string REFUSED_LIST = 'copy_photos.error.list';
    public const string NOT_SAVED = 'copy_photos.error.not_saved';

    public function __construct(
        private MessageBusInterface $messageBus,
        private ValidatorInterface $validator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws CollectionItemNotFound
     */
    public function attach(string $collectionItemId, string $playerId, UploadedFile $photo, null|UploadedImageMetadata $browserMetadata): null|string
    {
        if ($photo->isValid() === false || count($this->validator->validate($photo, FinishedPuzzlePhoto::constraint())) > 0) {
            return self::REFUSED_UNREADABLE;
        }

        try {
            $this->messageBus->dispatch(new AddCopyPhoto(
                copyPhotoId: Uuid::uuid7(),
                collectionItemId: $collectionItemId,
                playerId: $playerId,
                photo: $photo,
                browserMetadata: $browserMetadata,
            ));
        } catch (NotPossibleOnThisList) {
            return self::REFUSED_LIST;
        } catch (CopyPhotoLimitReached) {
            return self::REFUSED_LIMIT;
        } catch (CopyPhotoUnreadable) {
            return self::REFUSED_UNREADABLE;
        } catch (HandlerFailedException $exception) {
            // Object storage or the database failing - nothing was stored; the player can try again
            $this->logger->warning('A photo of a copy could not be stored', [
                'exception' => $exception,
            ]);

            return self::NOT_SAVED;
        }

        return null;
    }
}
