<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\StopwatchAlreadyStarted;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\StartStopwatch;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\StopwatchCommonStart;
use SpeedPuzzling\Web\Services\StopwatchOldPage;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class StartStopwatchHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private StopwatchRepository $stopwatchRepository,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private StopwatchCommonStart $stopwatchCommonStart,
        private StopwatchOldPage $stopwatchOldPage,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PuzzleNotFound
     * @throws StopwatchAlreadyStarted
     */
    public function __invoke(StartStopwatch $message): void
    {
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);

        $tappedAt = $this->clock->now()->modify(sprintf('-%d milliseconds', $message->tappedMillisecondsAgo));

        // The page makes the id: a Start sent again (its answer was lost) finds its stopwatch and changes nothing. One that
        // never ran starts now, with the puzzle it has
        try {
            $existing = $this->stopwatchRepository->get($message->stopwatchId->toString());

            if ($existing->isOwnedBy($player) === false) {
                throw new StopwatchAlreadyStarted();
            }

            if ($existing->status === StopwatchStatus::NotStarted && $existing->isShared()) {
                // Somebody may be joining at this moment: they are in before the start, or join the one that runs
                $existing = $this->stopwatchRepository->getForPeople($message->stopwatchId->toString());
            }

            if ($existing->kind === StopwatchKind::Together) {
                $this->stopwatchOldPage->start($existing, $tappedAt);

                return;
            }

            if ($existing->status === StopwatchStatus::NotStarted) {
                $existing->start($tappedAt);

                if ($existing->hasCommonStart()) {
                    $this->stopwatchCommonStart->forEverybody($existing);
                }
            }

            return;
        } catch (StopwatchNotFound) {
            // A new one
        }
        $puzzle = $message->puzzleId !== null ? $this->puzzleRepository->get($message->puzzleId) : null;

        // A puzzle a competition keeps secret is nobody's to time but its organisers' (SecretPuzzleAccess) - a stopwatch
        // shows its name. Its organisers may: a running stopwatch is no stored record, the time is saved after the reveal
        if ($puzzle !== null) {
            $this->secretPuzzleAccess->assertPuzzleUsableBy($puzzle, $player->id->toString());
        }

        $stopwatch = new Stopwatch(
            $message->stopwatchId,
            $player,
            $puzzle,
        );

        $stopwatch->start($tappedAt);

        $this->entityManager->persist($stopwatch);
    }
}
