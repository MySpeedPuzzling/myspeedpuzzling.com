<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\DeleteUnofficialResultPhotos;
use SpeedPuzzling\Web\Services\UnofficialResults\UnofficialResultPhotos;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Deletes the objects of unofficial results' photos nobody holds any more - after the commit that let go of them, never
 * throwing (UnofficialResultPhotos::delete())
 */
#[AsMessageHandler]
readonly final class DeleteUnofficialResultPhotosHandler
{
    public function __construct(
        private UnofficialResultPhotos $photos,
    ) {
    }

    public function __invoke(DeleteUnofficialResultPhotos $message): void
    {
        $this->photos->delete($message->paths);
    }
}
