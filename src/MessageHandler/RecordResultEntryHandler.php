<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\RecordResultEntry;
use SpeedPuzzling\Web\Repository\ResultEntryRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RecordResultEntryHandler
{
    public function __construct(
        private ResultEntryRepository $resultEntryRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordResultEntry $message): void
    {
        $this->resultEntryRepository->recordOnce($message->resultId, $message->playerId, $message->device, $this->clock->now());
    }
}
