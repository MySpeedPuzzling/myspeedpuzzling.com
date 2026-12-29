<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Services\PuzzlesLending;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Exceptions\CannotLendToSelf;
use SpeedPuzzling\Web\Exceptions\MultiscanBatchRejected;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\LendPuzzlesToPlayer;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Value\MultiscanAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class LendPuzzlesToPlayerHandler
{
    public function __construct(
        private MultiscanBatchGuard $guard,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private PuzzlesLending $puzzlesLending,
        private SecretPuzzleAccess $secretPuzzleAccess,
    ) {
    }

    /**
     * @throws MultiscanBatchRejected
     * @throws CannotLendToSelf
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws PuzzleNotRevealedYet
     */
    public function __invoke(LendPuzzlesToPlayer $message): void
    {
        // A secret competition puzzle takes nothing personal before its reveal - from anybody (SecretPuzzleAccess)
        $this->secretPuzzleAccess->assertAllWritableBy($message->puzzleIds, $message->ownerPlayerId);

        if ($message->borrowerPlayerId === null && ($message->borrowerName === null || trim($message->borrowerName) === '')) {
            throw new MultiscanBatchRejected(null, 'missing_person');
        }

        if ($message->borrowerPlayerId === $message->ownerPlayerId) {
            throw new CannotLendToSelf();
        }

        $owner = $this->playerRepository->get($message->ownerPlayerId);
        $borrower = $message->borrowerPlayerId !== null ? $this->playerRepository->get($message->borrowerPlayerId) : null;
        $borrowerName = $borrower === null ? $message->borrowerName : null;

        $puzzles = $this->puzzleRepository->getMany($message->puzzleIds);

        $this->guard->check(MultiscanAction::Lend, $message->ownerPlayerId, $message->puzzleIds);

        // In the order they were picked
        $this->puzzlesLending->lend($owner, $owner, null, $borrower, $borrowerName, $puzzles, $message->notes);
    }
}
