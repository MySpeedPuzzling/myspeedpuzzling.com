<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\StopwatchAlreadyFinished;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\AssignStopwatchPuzzle;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\StopwatchNews;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AssignStopwatchPuzzleHandler
{
    public function __construct(
        private StopwatchRepository $stopwatchRepository,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private StopwatchPersonRepository $stopwatchPersonRepository,
        private StopwatchNews $stopwatchNews,
    ) {
    }

    /**
     * @throws StopwatchNotFound
     * @throws PuzzleNotFound
     * @throws StopwatchAlreadyFinished
     */
    public function __invoke(AssignStopwatchPuzzle $message): void
    {
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        $stopwatch = $this->stopwatchRepository->get($message->stopwatchId->toString());

        // Somebody else's stopwatch is not there for this player
        if ($stopwatch->isUsedBy($player) === false) {
            throw new StopwatchNotFound();
        }

        $puzzle = $message->puzzleId !== null ? $this->puzzleRepository->get($message->puzzleId) : null;

        // The same rule as a stopwatch started on the puzzle (StartStopwatchHandler): a secret one only for its organisers
        if ($puzzle !== null) {
            $this->secretPuzzleAccess->assertPuzzleUsableBy($puzzle, $player->id->toString());
        }

        $stopwatch->assignPuzzle($puzzle);

        if ($stopwatch->isShared()) {
            $this->stopwatchNews->tell($stopwatch, $this->stopwatchPersonRepository->withThoseGone($stopwatch), except: $player);
        }
    }
}
