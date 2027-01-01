<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PuzzleChessGameNotFound;
use SpeedPuzzling\Web\Message\LeavePuzzleChessGame;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleChessGameRepository;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Services\PuzzleChess\PuzzleChessPeople;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class LeavePuzzleChessGameHandler
{
    public function __construct(
        private IdLock $idLock,
        private PlayerRepository $playerRepository,
        private PuzzleChessGameRepository $gameRepository,
        private PuzzleChessPeople $people,
    ) {
    }

    /**
     * @throws PuzzleChessGameNotFound
     */
    public function __invoke(LeavePuzzleChessGame $message): void
    {
        $this->idLock->lockUntilCommit($message->gameId);
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        $game = $this->gameRepository->getPlayedBy($message->gameId, $player);

        // Whoever kept it deletes it. Gone from it, nobody could any more
        if ($game->isSavedBy($player)) {
            throw new PuzzleChessGameNotFound();
        }

        $this->people->leave($game, $player);
    }
}
