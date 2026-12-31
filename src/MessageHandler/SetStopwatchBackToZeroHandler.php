<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\SetStopwatchBackToZero;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SetStopwatchBackToZeroHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PlayerRepository $playerRepository,
        private StopwatchRepository $stopwatchRepository,
        private StopwatchPersonRepository $stopwatchPersonRepository,
    ) {
    }

    /**
     * @throws StopwatchNotFound
     */
    public function __invoke(SetStopwatchBackToZero $message): void
    {
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        $new = $this->stopwatchRepository->find($message->newStopwatchId->toString());

        if ($new !== null) {
            // The page makes the new id: sent again, everything is done
            if ($new->isOwnedBy($player) && $message->newStopwatchId->equals($message->stopwatchId) === false) {
                return;
            }

            throw new StopwatchNotFound();
        }

        $old = $this->stopwatchRepository->get($message->stopwatchId->toString());

        if ($old->isOwnedBy($player) === false || $old->status === StopwatchStatus::Finished) {
            throw new StopwatchNotFound();
        }

        // The puzzle it has already, so nobody asks again whether they may use it
        $new = new Stopwatch($message->newStopwatchId, $player, $old->puzzle);
        $new->name = $old->name;
        $this->entityManager->persist($new);

        // Also who is gone: somebody taken out must not come back by way of a new stopwatch
        foreach ($this->stopwatchPersonRepository->withThoseGone($old) as $person) {
            $person->goesOnWith($new);
        }

        $this->entityManager->remove($old);
    }
}
