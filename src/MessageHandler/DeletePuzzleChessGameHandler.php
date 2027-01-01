<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PuzzleChessGameNotFound;
use SpeedPuzzling\Web\Message\DeletePuzzleChessGame;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleChessGameRepository;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class DeletePuzzleChessGameHandler
{
    public function __construct(
        private IdLock $idLock,
        private PlayerRepository $playerRepository,
        private PuzzleChessGameRepository $gameRepository,
    ) {
    }

    /**
     * @throws PuzzleChessGameNotFound
     */
    public function __invoke(DeletePuzzleChessGame $message): void
    {
        $this->idLock->lockUntilCommit($message->gameId);
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        $game = $this->gameRepository->getPlayedBy($message->gameId, $player);

        if ($game->isSavedBy($player) === false) {
            throw new PuzzleChessGameNotFound();
        }

        $this->gameRepository->delete($game);
    }
}
