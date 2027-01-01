<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Services\StopwatchInvitations;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\RemoveStopwatchPerson;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\StopwatchNews;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemoveStopwatchPersonHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private StopwatchRepository $stopwatchRepository,
        private StopwatchPersonRepository $stopwatchPersonRepository,
        private StopwatchInvitations $stopwatchInvitations,
        private StopwatchNews $stopwatchNews,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws StopwatchNotFound
     */
    public function __invoke(RemoveStopwatchPerson $message): void
    {
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        $stopwatch = $this->stopwatchRepository->getForPeople($message->stopwatchId->toString());

        if ($stopwatch->isOwnedBy($player) === false || $stopwatch->takesPeople($this->clock->now()) === false) {
            throw new StopwatchNotFound();
        }

        $person = $this->stopwatchPersonRepository->find($message->personId);

        // Tapped twice, or gone on another device: nothing is left to do
        if ($person === null || $person->stopwatch->id->equals($stopwatch->id) === false) {
            return;
        }

        // A name cannot come back by itself
        if ($person->player === null) {
            $this->stopwatchPersonRepository->delete($person);

            if ($stopwatch->isShared()) {
                $this->stopwatchNews->tell($stopwatch, $this->stopwatchPersonRepository->withThoseGone($stopwatch), except: $player);
            }

            return;
        }

        $person->takenOut($this->clock->now());
        $this->stopwatchInvitations->takeBack($person);
        // Whoever photographed it for them shall not have it either
        $stopwatch->closeJoining();

        if ($stopwatch->isShared()) {
            $this->stopwatchNews->tell($stopwatch, $this->stopwatchPersonRepository->withThoseGone($stopwatch), except: $player, also: $person->player);
        }
    }
}
