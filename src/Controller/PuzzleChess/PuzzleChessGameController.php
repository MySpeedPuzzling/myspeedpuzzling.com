<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleChess;

use SpeedPuzzling\Web\Query\GetPuzzleChessGames;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * One kept game: who won and by how much, and its puzzle into the solved ones of everybody who played
 */
final class PuzzleChessGameController extends AbstractPuzzleChessGameController
{
    public function __construct(
        readonly private GetPuzzleChessGames $getPuzzleChessGames,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle-sachy/nase-hry/{gameId}',
            'en' => '/en/puzzle-chess/games/{gameId}',
            'es' => '/es/ajedrez-de-puzzles/partidas/{gameId}',
            'ja' => '/ja/パズルチェス/対局/{gameId}',
            'fr' => '/fr/echecs-puzzle/parties/{gameId}',
            'de' => '/de/puzzle-schach/spiele/{gameId}',
        ],
        name: 'puzzle_chess_kept_game',
        requirements: ['gameId' => Requirement::UID_RFC4122],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $gameId): Response
    {
        return self::unlisted($this->render('puzzle_chess/one_game.html.twig', [
            'game' => $this->getPuzzleChessGames->one($gameId, $this->reader()->playerId),
            // The phone comes here once the server said yes
            'is_just_saved' => $request->query->has('saved'),
        ]));
    }
}
