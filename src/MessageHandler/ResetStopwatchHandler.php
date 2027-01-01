<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\ResetStopwatch;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\StopwatchCommonStart;
use SpeedPuzzling\Web\Services\StopwatchNews;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ResetStopwatchHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PlayerRepository $playerRepository,
        private StopwatchRepository $stopwatchRepository,
        private StopwatchPersonRepository $stopwatchPersonRepository,
        private StopwatchNews $stopwatchNews,
        private StopwatchCommonStart $stopwatchCommonStart,
    ) {
    }

    /**
     * @throws StopwatchNotFound
     */
    public function __invoke(ResetStopwatch $message): void
    {
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        $stopwatch = $this->stopwatchRepository->get($message->stopwatchId->toString());

        // Somebody else's stopwatch is not there for this player
        if ($stopwatch->isOwnedBy($player) === false) {
            throw new StopwatchNotFound();
        }

        if ($stopwatch->isShared()) {
            $this->stopwatchNews->tell($stopwatch, $this->stopwatchPersonRepository->withThoseGone($stopwatch), except: $player);
        } elseif ($stopwatch->hasCommonStart()) {
            $this->stopwatchCommonStart->withoutClock($stopwatch);
        }

        $this->entityManager->remove($stopwatch);
    }
}
