<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Services\StopwatchInvitations;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Exceptions\TooManyStopwatchPeople;
use SpeedPuzzling\Web\Message\AddStopwatchPeople;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\StopwatchNews;
use SpeedPuzzling\Web\Services\StopwatchPeople;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AddStopwatchPeopleHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private StopwatchRepository $stopwatchRepository,
        private StopwatchPeople $stopwatchPeople,
        private StopwatchPersonRepository $stopwatchPersonRepository,
        private StopwatchNews $stopwatchNews,
        private StopwatchInvitations $stopwatchInvitations,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Any time before the result is saved, running or not (Stopwatch::takesPeople())
     *
     * @throws StopwatchNotFound
     * @throws TooManyStopwatchPeople
     */
    public function __invoke(AddStopwatchPeople $message): void
    {
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        $stopwatch = $this->stopwatchRepository->getForPeople($message->stopwatchId->toString());

        if ($stopwatch->isOwnedBy($player) === false || $stopwatch->takesPeople($this->clock->now()) === false) {
            throw new StopwatchNotFound();
        }

        $this->stopwatchInvitations->send($stopwatch, $this->stopwatchPeople->add($stopwatch, $player, $message->people), $message->isInviting);

        if ($stopwatch->isShared()) {
            // Who joined before: the new ones are no more than names yet
            $this->stopwatchNews->tell($stopwatch, $this->stopwatchPersonRepository->withThoseGone($stopwatch), except: $player);
        }
    }
}
