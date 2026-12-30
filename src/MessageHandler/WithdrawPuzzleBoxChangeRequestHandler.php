<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestAlreadyDecided;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestNotFound;
use SpeedPuzzling\Web\Message\WithdrawPuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxChangeRequestRepository;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxChangeRequests;
use SpeedPuzzling\Web\Value\PuzzleBoxChangeOutdatedReason;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class WithdrawPuzzleBoxChangeRequestHandler
{
    public function __construct(
        private PuzzleBoxChangeRequestRepository $changeRequestRepository,
        private PuzzleBoxChangeRequests $changeRequests,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PuzzleBoxChangeRequestNotFound Also for somebody else's
     * @throws PuzzleBoxChangeRequestAlreadyDecided
     * @throws PlayerNotFound
     */
    public function __invoke(WithdrawPuzzleBoxChangeRequest $message): void
    {
        $player = $this->playerRepository->get($message->playerId);

        if ($this->changeRequestRepository->get($message->changeRequestId)->isFrom($player) === false) {
            throw new PuzzleBoxChangeRequestNotFound();
        }

        $this->changeRequests->lockedForDecision($message->changeRequestId)->close(PuzzleBoxChangeOutdatedReason::Withdrawn, $this->clock->now());
    }
}
