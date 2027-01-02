<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StopwatchCouldNotBePaused;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\StopStopwatch;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\StopwatchOldPage;
use SpeedPuzzling\Web\Value\StopwatchKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class StopStopwatchHandler
{
    public function __construct(
        private StopwatchRepository $stopwatchRepository,
        private PlayerRepository $playerRepository,
        private StopwatchOldPage $stopwatchOldPage,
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

        $player = $this->playerRepository->findByUserId($message->userId);

        // Somebody else's stopwatch is not there for this player
        if ($player === null || $stopwatch->isOwnedBy($player) === false) {
            throw new StopwatchNotFound();
        }

        if ($stopwatch->kind === StopwatchKind::Together) {
            $this->stopwatchOldPage->stop($stopwatch, $message->shownTotalMilliseconds, $message->lap);

            return;
        }

        // Sent again (its answer was lost, another tab) after the lap it was tapped on ended: already done
        if ($message->lap !== null && $stopwatch->lapCount() !== $message->lap) {
            return;
        }

        $stopwatch->pause($this->clock->now(), $message->shownTotalMilliseconds);
    }
}
