<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CopyPhotoNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidCopyPhotoCaption;
use SpeedPuzzling\Web\Message\CaptionCopyPhoto;
use SpeedPuzzling\Web\Repository\CopyPhotoRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The caption of a photo of the owner's copy: plain text, at most CopyPhotoLimits::CAPTION_MAX characters, empty =
 * none (CopyPhoto::changeCaption() decides - InvalidCopyPhotoCaption, 422, nothing changed).
 */
#[AsMessageHandler]
readonly final class CaptionCopyPhotoHandler
{
    public function __construct(
        private CopyPhotoRepository $copyPhotoRepository,
    ) {
    }

    /**
     * @throws CopyPhotoNotFound
     * @throws InvalidCopyPhotoCaption
     */
    public function __invoke(CaptionCopyPhoto $message): void
    {
        $photo = $this->copyPhotoRepository->getOnItemOf($message->copyPhotoId, $message->collectionItemId, $message->playerId);

        $photo->changeCaption($message->caption);
    }
}
