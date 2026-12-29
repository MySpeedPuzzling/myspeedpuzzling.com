<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Services\PuzzlesLending;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\LendPuzzleToPlayer;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class LendPuzzleToPlayerHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private PuzzlesLending $puzzlesLending,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws PuzzleNotRevealedYet
     */
    public function __invoke(LendPuzzleToPlayer $message): void
    {
        $owner = $this->playerRepository->get($message->ownerPlayerId);
        $puzzle = $this->puzzleRepository->get($message->puzzleId);
        // A secret competition puzzle takes nothing personal before its reveal - from anybody (SecretPuzzleAccess)
        $this->secretPuzzleAccess->assertPuzzleWritableBy($puzzle, $message->ownerPlayerId);

        // Resolve borrower - either registered player or plain text name
        $borrower = null;
        $borrowerName = null;

        if ($message->borrowerPlayerId !== null) {
            $borrower = $this->playerRepository->get($message->borrowerPlayerId);
        } else {
            $borrowerName = $message->borrowerName;
        }

        $this->puzzlesLending->lend($owner, $owner, null, $borrower, $borrowerName, [$puzzle], $message->notes);
    }
}
