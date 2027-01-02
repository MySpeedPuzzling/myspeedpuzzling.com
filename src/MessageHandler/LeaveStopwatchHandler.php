<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Services\StopwatchInvitations;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\StopwatchPerson;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\LeaveStopwatch;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\StopwatchNews;
use SpeedPuzzling\Web\Services\StopwatchSameClock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class LeaveStopwatchHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private StopwatchRepository $stopwatchRepository,
        private StopwatchPersonRepository $stopwatchPersonRepository,
        private StopwatchInvitations $stopwatchInvitations,
        private StopwatchNews $stopwatchNews,
        private StopwatchSameClock $stopwatchSameClock,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws StopwatchNotFound
     */
    public function __invoke(LeaveStopwatch $message): void
    {
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        $stopwatch = $this->stopwatchRepository->getForPeople($message->stopwatchId->toString());
        $everybody = $this->stopwatchPersonRepository->withThoseGone($stopwatch);
        $person = array_find($everybody, static fn (StopwatchPerson $person): bool => $person->player?->id->equals($player->id) === true);

        // On a stopwatch of one phone that nobody else can have on theirs they are a name on somebody's list, and nobody told them
        if ($person === null || ($stopwatch->isShared() === false && $this->stopwatchSameClock->mayBeJoined($stopwatch, $this->clock->now()) === false)) {
            throw new StopwatchNotFound();
        }

        // Tapped twice
        if ($person->isGone()) {
            return;
        }

        $person->leaves($this->clock->now());
        $this->stopwatchInvitations->takeBack($person);
        $this->stopwatchNews->tell($stopwatch, $everybody, except: $player);
    }
}
