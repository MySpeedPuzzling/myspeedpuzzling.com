<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleChess;

use SpeedPuzzling\Web\Query\GetPuzzleChessGames;
use Symfony\Component\HttpFoundation\Request;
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
    public function __invoke(Request $request): Response
    {
        $playerId = $this->reader()->playerId;
        $from = max(0, $request->query->getInt('from'));
        $games = $this->getPuzzleChessGames->page($playerId, $from);
        $isFrame = $request->headers->get('Turbo-Frame') === 'chess-games-from-' . $from;

        $response = $this->render($isFrame ? 'puzzle_chess/_games_more.html.twig' : 'puzzle_chess/games.html.twig', [
            'games' => array_slice($games, 0, GetPuzzleChessGames::PAGE),
            'from' => $from,
            'next_from' => count($games) > GetPuzzleChessGames::PAGE ? $from + GetPuzzleChessGames::PAGE : null,
            'scores' => $from === 0 ? $this->getPuzzleChessGames->scores($playerId) : [],
        ]);
        // The page and its next rows share the address
        $response->setVary('Turbo-Frame', false);

        return self::unlisted($response);
    }
}
