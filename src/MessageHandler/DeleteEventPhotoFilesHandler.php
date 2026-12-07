<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\DeleteEventPhotoFiles;
use SpeedPuzzling\Web\Services\DeleteUnreferencedStoredFiles;
use SpeedPuzzling\Web\Value\EventPhotoLimits;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Only event photos are ever deleted here (`competitions/<event>/photos|community/<id>.jpg` - never an event's logo
 * beside them), and only those no row references any more. A storage problem never fails this handler.
 */
#[AsMessageHandler]
readonly final class DeleteEventPhotoFilesHandler
{
    public function __construct(
        private DeleteUnreferencedStoredFiles $deleteUnreferencedStoredFiles,
    ) {
    }

    public function __invoke(DeleteEventPhotoFiles $message): void
    {
        $paths = array_values(array_filter($message->paths, EventPhotoLimits::isEventPhotoPath(...)));

        if ($paths !== []) {
            ($this->deleteUnreferencedStoredFiles)($paths);
        }
    }
}
