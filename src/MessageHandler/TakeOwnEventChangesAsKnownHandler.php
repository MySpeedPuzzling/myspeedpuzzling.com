<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\TakeOwnEventChangesAsKnown;
use SpeedPuzzling\Web\Repository\EventAsToldRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class TakeOwnEventChangesAsKnownHandler
{
    public function __construct(
        private EventAsToldRepository $eventAsToldRepository,
    ) {
    }

    public function __invoke(TakeOwnEventChangesAsKnown $message): void
    {
        foreach ($this->eventAsToldRepository->ofPlayerAt($message->playerId, $message->competitionIds) as $told) {
            $told->startAnew();
        }
    }
}
