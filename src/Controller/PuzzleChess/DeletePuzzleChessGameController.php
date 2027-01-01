<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleChess;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\DeletePuzzleChessGame;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Whoever kept the game deletes it for everybody
 */
final class DeletePuzzleChessGameController extends AbstractPuzzleChessGameController
{
    #[Route(
        path: [
            'cs' => '/puzzle-sachy/nase-hry/{gameId}/smazat',
            'en' => '/en/puzzle-chess/games/{gameId}/delete',
            'es' => '/es/ajedrez-de-puzzles/partidas/{gameId}/eliminar',
            'ja' => '/ja/パズルチェス/対局/{gameId}/削除',
            'fr' => '/fr/echecs-puzzle/parties/{gameId}/supprimer',
            'de' => '/de/puzzle-schach/spiele/{gameId}/loeschen',
        ],
        name: 'puzzle_chess_kept_game_delete',
        requirements: ['gameId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $gameId): Response
    {
        $this->messageBus->dispatch(new DeletePuzzleChessGame(Uuid::fromString($gameId), $this->whoPosts($request)));
        $this->addFlash('success', $this->translator->trans('puzzle_chess.flash.deleted'));

        return $this->redirectToRoute('puzzle_chess_kept_games', status: Response::HTTP_SEE_OTHER);
    }
}
