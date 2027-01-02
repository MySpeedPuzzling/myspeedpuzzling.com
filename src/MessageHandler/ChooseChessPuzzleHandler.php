<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PuzzleChessGameNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\ChooseChessPuzzle;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleChessGameRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ChooseChessPuzzleHandler
{
    public function __construct(
        private IdLock $idLock,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private PuzzleChessGameRepository $gameRepository,
        private SecretPuzzleAccess $secretPuzzleAccess,
    ) {
    }

    /**
     * @throws PuzzleChessGameNotFound
     * @throws PuzzleNotFound also for a secret one
     */
    public function __invoke(ChooseChessPuzzle $message): void
    {
        $this->idLock->lockUntilCommit($message->gameId);
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        $game = $this->gameRepository->getPlayedBy($message->gameId, $player);

        // Somebody else of them was faster. It may be a secret for this one, so nothing is said about it
        if ($game->puzzle !== null) {
            return;
        }

        $puzzle = $this->puzzleRepository->get($message->puzzleId);
        $this->secretPuzzleAccess->assertPuzzleUsableBy($puzzle, $player->id->toString());
        $game->playedWith($puzzle);
    }
}
