<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleChess;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\LeavePuzzleChessGame;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * "Remove from my games", for everybody but who kept it
 */
final class LeavePuzzleChessGameController extends AbstractPuzzleChessGameController
{
    #[Route(
        path: [
            'cs' => '/puzzle-sachy/nase-hry/{gameId}/odebrat',
            'en' => '/en/puzzle-chess/games/{gameId}/remove',
            'es' => '/es/ajedrez-de-puzzles/partidas/{gameId}/quitar',
            'ja' => '/ja/パズルチェス/対局/{gameId}/外す',
            'fr' => '/fr/echecs-puzzle/parties/{gameId}/retirer',
            'de' => '/de/puzzle-schach/spiele/{gameId}/entfernen',
        ],
        name: 'puzzle_chess_kept_game_leave',
        requirements: ['gameId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $gameId): Response
    {
        $this->messageBus->dispatch(new LeavePuzzleChessGame(Uuid::fromString($gameId), $this->whoPosts($request)));
        $this->addFlash('success', $this->translator->trans('puzzle_chess.flash.left'));

        return $this->redirectToRoute('puzzle_chess_kept_games', status: Response::HTTP_SEE_OTHER);
    }
}
