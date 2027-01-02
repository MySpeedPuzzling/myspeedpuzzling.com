<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StopwatchCouldNotBeResumed;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\ResumeStopwatch;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\StopwatchOldPage;
use SpeedPuzzling\Web\Value\StopwatchKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ResumeStopwatchHandler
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
     * @throws StopwatchCouldNotBeResumed
     */
    public function __invoke(ResumeStopwatch $message): void
    {
        $stopwatch = $this->stopwatchRepository->get($message->stopwatchId->toString());

        $player = $this->playerRepository->findByUserId($message->userId);

        // Somebody else's stopwatch is not there for this player
        if ($player === null || $stopwatch->isOwnedBy($player) === false) {
            throw new StopwatchNotFound();
        }

        $tappedAt = $this->clock->now()->modify(sprintf('-%d milliseconds', $message->tappedMillisecondsAgo));

        if ($stopwatch->kind === StopwatchKind::Together) {
            $this->stopwatchOldPage->resume($stopwatch, $tappedAt, $message->lap);

            return;
        }

        // Sent again (its answer was lost, another tab) after its lap began: already done
        if ($message->lap !== null && $stopwatch->lapCount() !== $message->lap) {
            return;
        }

        $stopwatch->resume($tappedAt);
    }
}
