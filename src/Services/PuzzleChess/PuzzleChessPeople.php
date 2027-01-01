<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleChess;

use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleChessGame;
use SpeedPuzzling\Web\Entity\PuzzleChessPlayer;
use SpeedPuzzling\Web\Repository\PuzzleChessGameRepository;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;

/**
 * Somebody goes from a kept game: by "Remove from my games", or with their account. Called in a handler's transaction
 */
readonly final class PuzzleChessPeople
{
    public function __construct(
        private PuzzleChessGameRepository $gameRepository,
        private IdLock $idLock,
    ) {
    }

    public function leave(PuzzleChessGame $game, Player $player): void
    {
        $people = $this->gameRepository->people($game);

        foreach ($people as $person) {
            if ($person->player !== null && $person->player->id->equals($player->id)) {
                $person->leave();
            }
        }

        // Nobody is left who could open it
        if (array_any($people, static fn (PuzzleChessPlayer $person): bool => $person->player !== null) === false) {
            $this->gameRepository->delete($game);
        }
    }

    public function accountIsGoing(Player $player): void
    {
        foreach ($this->gameRepository->playedBy($player) as $game) {
            $this->idLock->lockUntilCommit($game->id);

            if ($game->isSavedBy($player)) {
                $game->forgetWhoSavedIt();
            }

            $this->leave($game, $player);
        }
    }
}
