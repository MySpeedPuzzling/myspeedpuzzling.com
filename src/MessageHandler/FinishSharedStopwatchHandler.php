<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\FinishSharedStopwatch;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\StopwatchUsers;
use SpeedPuzzling\Web\Value\StopwatchKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class FinishSharedStopwatchHandler
{
    public function __construct(
        private StopwatchRepository $stopwatchRepository,
        private PlayerRepository $playerRepository,
        private StopwatchUsers $stopwatchUsers,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Saved already, by somebody else or by the same form sent twice: the first result stays
     *
     * @throws StopwatchNotFound deleted or set back meanwhile, or they are not in it any more
     */
    public function __invoke(FinishSharedStopwatch $message): void
    {
        $player = $this->playerRepository->findByUserId($message->userId);
        $stopwatch = $this->stopwatchRepository->getForPeople($message->stopwatchId->toString());

        if ($player === null || $stopwatch->kind !== StopwatchKind::Together || $this->stopwatchUsers->isUsedBy($stopwatch, $player) === false) {
            throw new StopwatchNotFound();
        }

        $stopwatch->finishTogether($player, $message->timeId, $this->clock->now());
    }
}
