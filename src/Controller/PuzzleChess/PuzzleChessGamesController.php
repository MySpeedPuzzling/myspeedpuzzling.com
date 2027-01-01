<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleChess;

use SpeedPuzzling\Web\Query\GetPuzzleChessGames;
use SpeedPuzzling\Web\Results\PuzzleChess\PuzzleChessScore;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Our games": what was kept, the newest first, and the score with everybody they played against one to one
 */
final class PuzzleChessGamesController extends AbstractPuzzleChessGameController
{
    public function __construct(
        readonly private GetPuzzleChessGames $getPuzzleChessGames,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle-sachy/nase-hry',
            'en' => '/en/puzzle-chess/games',
            'es' => '/es/ajedrez-de-puzzles/partidas',
            'ja' => '/ja/パズルチェス/対局',
            'fr' => '/fr/echecs-puzzle/parties',
            'de' => '/de/puzzle-schach/spiele',
        ],
        name: 'puzzle_chess_kept_games',
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        $games = $this->getPuzzleChessGames->ofPlayer($this->reader()->playerId);

        return self::unlisted($this->render('puzzle_chess/games.html.twig', [
            'games' => $games,
            'scores' => PuzzleChessScore::among($games),
        ]));
    }
}
