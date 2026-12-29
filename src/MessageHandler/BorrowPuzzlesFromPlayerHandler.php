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
use SpeedPuzzling\Web\Message\BorrowPuzzlesFromPlayer;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Value\MultiscanAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class BorrowPuzzlesFromPlayerHandler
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
    public function __invoke(BorrowPuzzlesFromPlayer $message): void
    {
        // A secret competition puzzle takes nothing personal before its reveal - from anybody (SecretPuzzleAccess)
        $this->secretPuzzleAccess->assertAllWritableBy($message->puzzleIds, $message->borrowerPlayerId);

        if ($message->ownerPlayerId === null && ($message->ownerName === null || trim($message->ownerName) === '')) {
            throw new MultiscanBatchRejected(null, 'missing_person');
        }

        if ($message->ownerPlayerId === $message->borrowerPlayerId) {
            throw new CannotLendToSelf();
        }

        $borrower = $this->playerRepository->get($message->borrowerPlayerId);
        $owner = $message->ownerPlayerId !== null ? $this->playerRepository->get($message->ownerPlayerId) : null;
        $ownerName = $owner === null ? $message->ownerName : null;

        $puzzles = $this->puzzleRepository->getMany($message->puzzleIds);

        $this->guard->check(MultiscanAction::Borrow, $message->borrowerPlayerId, $message->puzzleIds);

        // In the order they were picked
        $this->puzzlesLending->lend($borrower, $owner, $ownerName, $borrower, null, $puzzles, $message->notes);
    }
}
