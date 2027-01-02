<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Services\StopwatchInvitations;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Exceptions\TooManyStopwatchPeople;
use SpeedPuzzling\Web\Message\PrepareStopwatch;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\StopwatchPeople;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class PrepareStopwatchHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private StopwatchRepository $stopwatchRepository,
        private StopwatchPeople $stopwatchPeople,
        private StopwatchInvitations $stopwatchInvitations,
        private SecretPuzzleAccess $secretPuzzleAccess,
    ) {
    }

    /**
     * @throws PuzzleNotFound
     * @throws StopwatchNotFound
     * @throws TooManyStopwatchPeople
     */
    public function __invoke(PrepareStopwatch $message): void
    {
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        $stopwatch = $this->stopwatchRepository->find($message->stopwatchId->toString());

        if ($stopwatch === null) {
            $puzzle = $message->puzzleId !== null ? $this->puzzleRepository->get($message->puzzleId) : null;

            // The same rule as a stopwatch started on the puzzle (StartStopwatchHandler): a secret one only for its organisers
            if ($puzzle !== null) {
                $this->secretPuzzleAccess->assertPuzzleUsableBy($puzzle, $player->id->toString());
            }

            $stopwatch = new Stopwatch($message->stopwatchId, $player, $puzzle);
            $stopwatch->isPlayedAs($message->kind);
        } elseif ($stopwatch->isOwnedBy($player) === false || $stopwatch->status === StopwatchStatus::Finished) {
            // The window makes the id. Sent twice it finds its own stopwatch, never somebody else's nor one whose result is saved
            throw new StopwatchNotFound();
        }

        // First the people: with too many of them nothing is prepared
        $new = $this->stopwatchPeople->add($stopwatch, $player, $message->people);
        $this->entityManager->persist($stopwatch);
        $this->stopwatchInvitations->send($stopwatch, $new, $message->isInviting);
    }
}
