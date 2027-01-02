<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\ShowStopwatchJoinCode;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\StopwatchJoinCode;
use SpeedPuzzling\Web\Services\StopwatchSameClock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ShowStopwatchJoinCodeHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private StopwatchRepository $stopwatchRepository,
        private StopwatchJoinCode $stopwatchJoinCode,
        private StopwatchSameClock $stopwatchSameClock,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws StopwatchNotFound
     */
    public function __invoke(ShowStopwatchJoinCode $message): void
    {
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        // Two pages of the owner at once must end with the same code
        $stopwatch = $this->stopwatchRepository->getForPeople($message->stopwatchId->toString());

        if ($stopwatch->isOwnedBy($player) === false || $this->stopwatchSameClock->mayBeJoined($stopwatch, $this->clock->now()) === false) {
            throw new StopwatchNotFound();
        }

        // The same code as before, also after it ran out: somebody may be in the middle of signing up with it
        $nonce = $stopwatch->joinNonce ?? StopwatchJoinCode::newNonce();
        $stopwatch->openJoining(
            nonce: $nonce,
            tokenHash: StopwatchJoinCode::hashOf($this->stopwatchJoinCode->fromNonce($nonce)),
            until: $this->clock->now()->modify('+' . StopwatchJoinCode::VALID_MINUTES . ' minutes'),
        );
    }
}
