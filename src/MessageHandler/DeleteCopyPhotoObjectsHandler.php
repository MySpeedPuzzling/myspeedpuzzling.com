<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\DeleteCopyPhotoObjects;
use SpeedPuzzling\Web\Services\DeleteUnreferencedStoredFiles;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * An object still referenced (the removal did not commit after all, or a copy of the item in another collection shares
 * it) stays - DeleteUnreferencedStoredFiles. A storage problem never fails this handler; the daily prune is the net.
 */
#[AsMessageHandler]
readonly final class DeleteCopyPhotoObjectsHandler
{
    public function __construct(
        private DeleteUnreferencedStoredFiles $deleteUnreferencedStoredFiles,
    ) {
    }

    public function __invoke(DeleteCopyPhotoObjects $message): void
    {
        ($this->deleteUnreferencedStoredFiles)($message->paths);
    }
}
