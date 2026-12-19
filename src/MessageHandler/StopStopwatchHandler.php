<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StopwatchCouldNotBePaused;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\StopStopwatch;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class StopStopwatchHandler
{
    public function __construct(
        private StopwatchRepository $stopwatchRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws StopwatchNotFound
     * @throws StopwatchCouldNotBePaused
     */
    public function __invoke(StopStopwatch $message): void
    {
        $stopwatch = $this->stopwatchRepository->get($message->stopwatchId->toString());

        // Somebody else's stopwatch is not there for this player
        if ($stopwatch->player->userId !== $message->userId) {
            throw new StopwatchNotFound();
        }

        // Sent again (its answer was lost, another tab) after the lap it was tapped on ended: already done
        if ($message->lap !== null && $stopwatch->lapCount() !== $message->lap) {
            return;
        }

        $stopwatch->pause($this->clock->now(), $message->shownTotalMilliseconds);
    }
}
