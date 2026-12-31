<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\RemoveStopwatchPerson;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemoveStopwatchPersonHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private StopwatchRepository $stopwatchRepository,
        private StopwatchPersonRepository $stopwatchPersonRepository,
    ) {
    }

    /**
     * @throws StopwatchNotFound
     */
    public function __invoke(RemoveStopwatchPerson $message): void
    {
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        $stopwatch = $this->stopwatchRepository->get($message->stopwatchId->toString());

        if ($stopwatch->isOwnedBy($player) === false || $stopwatch->status === StopwatchStatus::Finished) {
            throw new StopwatchNotFound();
        }

        $person = $this->stopwatchPersonRepository->find($message->personId);

        // Tapped twice, or gone on another device: nothing is left to do
        if ($person !== null && $person->stopwatch->id->equals($stopwatch->id)) {
            $this->stopwatchPersonRepository->delete($person);
        }
    }
}
