<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\RecordImportRowPhoto;
use SpeedPuzzling\Web\Repository\DataImportRowRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RecordImportRowPhotoHandler
{
    public function __construct(
        private DataImportRowRepository $rowRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordImportRowPhoto $message): void
    {
        $this->rowRepository->find($message->rowId)?->photoSettled($message->photo, $this->clock->now());
    }
}
