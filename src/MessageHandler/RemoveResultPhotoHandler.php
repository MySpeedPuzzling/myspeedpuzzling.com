<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\RemoveResultPhoto;
use SpeedPuzzling\Web\Message\TakeResultPhotoOff;
use SpeedPuzzling\Web\Services\DeleteUnreferencedStoredFiles;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * docs/features/result-photos.md §5 - see RemoveResultPhoto.
 *
 * The stored object goes; renditions imgproxy made of it stay in the images-cache and Cloudflare until they fall out
 * (the doc's "Cached copies") - nothing on the site links them any more.
 */
#[AsMessageHandler]
readonly final class RemoveResultPhotoHandler
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private DeleteUnreferencedStoredFiles $deleteUnreferencedStoredFiles,
    ) {
    }

    /**
     * @return list<string> the paths deleted from storage
     */
    public function __invoke(RemoveResultPhoto $message): array
    {
        $envelope = $this->messageBus->dispatch(new TakeResultPhotoOff(
            solvingTimeId: $message->solvingTimeId,
            path: $message->path,
            adminId: $message->adminId,
            reason: $message->reason,
        ));

        /** @var list<string> $removed */
        $removed = $envelope->last(HandledStamp::class)?->getResult() ?? [];

        // Committed: the photo goes from storage too (unless something still points at it - a copy that shares it)
        return ($this->deleteUnreferencedStoredFiles)($removed);
    }
}
