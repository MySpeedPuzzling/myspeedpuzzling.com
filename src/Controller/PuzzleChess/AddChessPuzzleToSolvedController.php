<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleChess;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleChessGameCannotBeSolved;
use SpeedPuzzling\Web\Message\AddChessPuzzleToSolved;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * "Add the puzzle to our solved ones"
 */
final class AddChessPuzzleToSolvedController extends AbstractPuzzleChessGameController
{
    #[Route(
        path: [
            'cs' => '/puzzle-sachy/nase-hry/{gameId}/slozeno',
            'en' => '/en/puzzle-chess/games/{gameId}/solved',
            'es' => '/es/ajedrez-de-puzzles/partidas/{gameId}/resuelto',
            'ja' => '/ja/パズルチェス/対局/{gameId}/完成',
            'fr' => '/fr/echecs-puzzle/parties/{gameId}/resolu',
            'de' => '/de/puzzle-schach/spiele/{gameId}/gepuzzelt',
        ],
        name: 'puzzle_chess_kept_game_solved',
        requirements: ['gameId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $gameId): Response
    {
        try {
            $this->messageBus->dispatch(new AddChessPuzzleToSolved(Uuid::fromString($gameId), $this->whoPosts($request)));
        } catch (HandlerFailedException $exception) {
            if ($exception->getPrevious() instanceof PuzzleChessGameCannotBeSolved === false) {
                throw $exception;
            }

            // Somebody left the game, or its puzzle is a secret again. The page shows what is possible now
            $this->addFlash('warning', $this->translator->trans('puzzle_chess.flash.cannot_be_solved'));
        }

        return $this->backToTheGame($request, $gameId);
    }
}
