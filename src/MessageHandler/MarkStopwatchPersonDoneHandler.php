<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\MarkStopwatchPersonDone;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\StopwatchNews;
use SpeedPuzzling\Web\Value\StopwatchKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class MarkStopwatchPersonDoneHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private StopwatchRepository $stopwatchRepository,
        private StopwatchPersonRepository $stopwatchPersonRepository,
        private StopwatchNews $stopwatchNews,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Also after the owner saved their own time: the others go on
     *
     * @throws StopwatchNotFound
     */
    public function __invoke(MarkStopwatchPersonDone $message): void
    {
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        $stopwatch = $this->stopwatchRepository->getForPeople($message->stopwatchId->toString());

        if ($stopwatch->isOwnedBy($player) === false || $stopwatch->kind !== StopwatchKind::Each || $stopwatch->startedAt() === null) {
            throw new StopwatchNotFound();
        }

        $person = $this->stopwatchPersonRepository->find($message->personId);

        // Gone meanwhile, or joined: then only their own phone stops them
        if ($person === null || $person->stopwatch->id->equals($stopwatch->id) === false || $person->isGone() || $person->isJoined()) {
            return;
        }

        // Sent again, or tapped on another device too: the first tap was the moment
        if (($person->doneAfterMilliseconds === null) === ($message->doneAfterMilliseconds === null)) {
            return;
        }

        $person->isDoneAfter($message->doneAfterMilliseconds === null ? null : $stopwatch->shownMilliseconds($message->doneAfterMilliseconds, $this->clock->now()));
        $this->stopwatchNews->tell($stopwatch, $this->stopwatchPersonRepository->withThoseGone($stopwatch), except: $player);
    }
}
