<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\DeleteHiddenResultObjects;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenResultPhotoStorage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class DeleteHiddenResultObjectsHandler
{
    public function __construct(
        private HiddenResultPhotoStorage $photoStorage,
    ) {
    }

    public function __invoke(DeleteHiddenResultObjects $message): void
    {
        $this->photoStorage->delete($message->paths);
    }
}
