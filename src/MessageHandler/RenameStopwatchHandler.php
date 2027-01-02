<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\RenameStopwatch;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\StopwatchUsers;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RenameStopwatchHandler
{
    public function __construct(
        private StopwatchRepository $stopwatchRepository,
        private PlayerRepository $playerRepository,
        private StopwatchUsers $stopwatchUsers,
    ) {
    }

    public function __invoke(RenameStopwatch $message): void
    {
        $stopwatch = $this->stopwatchRepository->get($message->stopwatchId->toString());

        $player = $this->playerRepository->findByUserId($message->userId);

        // Somebody else's stopwatch is not there for this player
        if ($player === null || $this->stopwatchUsers->isUsedBy($stopwatch, $player) === false) {
            throw new StopwatchNotFound();
        }

        $stopwatch->rename($message->name);
    }
}
