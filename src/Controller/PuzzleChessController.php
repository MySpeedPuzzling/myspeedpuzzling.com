<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Services\PuzzleChessFeature;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Puzzle chess (docs/features/puzzle-chess.md): two people, one puzzle, one phone between them. For everybody, without an account
 * too. The server only hands the page over, the game lives on the phone.
 */
final class PuzzleChessController extends AbstractController
{
    public function __construct(
        readonly private PuzzleChessFeature $puzzleChessFeature,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle-sachy',
            'en' => '/en/puzzle-chess',
            'es' => '/es/ajedrez-de-puzzles',
            'ja' => '/ja/パズルチェス',
            'fr' => '/fr/echecs-puzzle',
            'de' => '/de/puzzle-schach',
        ],
        name: 'puzzle_chess',
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        if (!$this->puzzleChessFeature->isOn()) {
            throw $this->createNotFoundException();
        }

        $response = $this->render('puzzle_chess/page.html.twig');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
