<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleChess;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ChooseChessPuzzle;
use SpeedPuzzling\Web\Query\GetPuzzleChessGames;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * "Which puzzle was it?": one field across every brand, as on the stopwatch. A game that has its puzzle keeps it
 */
final class ChooseChessPuzzleController extends AbstractPuzzleChessGameController
{
    public function __construct(
        readonly private GetPuzzleChessGames $getPuzzleChessGames,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle-sachy/nase-hry/{gameId}/puzzle',
            'en' => '/en/puzzle-chess/games/{gameId}/puzzle',
            'es' => '/es/ajedrez-de-puzzles/partidas/{gameId}/puzzle',
            'ja' => '/ja/パズルチェス/対局/{gameId}/パズル',
            'fr' => '/fr/echecs-puzzle/parties/{gameId}/puzzle',
            'de' => '/de/puzzle-schach/spiele/{gameId}/puzzle',
        ],
        name: 'puzzle_chess_kept_game_puzzle',
        requirements: ['gameId' => Requirement::UID_RFC4122],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $gameId): Response
    {
        $game = $this->getPuzzleChessGames->one($gameId, $this->reader()->playerId);

        if ($request->isMethod('POST')) {
            $userId = $this->whoPosts($request);
            $puzzleId = $request->request->getString('puzzle');

            if (Uuid::isValid($puzzleId)) {
                $this->messageBus->dispatch(new ChooseChessPuzzle(Uuid::fromString($gameId), $userId, $puzzleId));

                return $this->backToTheGame($request, $gameId);
            }
        } elseif ($game->puzzle !== null || $game->isPuzzleSecret) {
            return $this->backToTheGame($request, $gameId);
        }

        // Sent without a puzzle: Turbo shows the answer to a form only when it is no 200
        return self::unlisted($this->render('puzzle_chess/which_puzzle.html.twig', [
            'game' => $game,
            'is_missing' => $request->isMethod('POST'),
        ], new Response(status: $request->isMethod('POST') ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK)));
    }
}
