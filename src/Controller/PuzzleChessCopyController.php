<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Services\OfflineCopyFiles;
use SpeedPuzzling\Web\Services\PageAppearance;
use SpeedPuzzling\Web\Services\PuzzleChessFeature;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Puzzle chess for a moment without a signal (docs/features/puzzle-chess.md): the page as the service worker keeps it, one per
 * language. The same for everybody: the path is on the `stateless` firewall, no session, no cookie, no user.
 *
 * Nobody asks who is looking, so it is there only once the page is open to everybody. A 404 makes the service worker throw a
 * stored one away.
 */
final class PuzzleChessCopyController extends AbstractController
{
    public function __construct(
        readonly private PuzzleChessFeature $puzzleChessFeature,
        readonly private OfflineCopyFiles $offlineCopyFiles,
        readonly private PageAppearance $pageAppearance,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle-chess-copy',
            'en' => '/en/puzzle-chess-copy',
            'es' => '/es/puzzle-chess-copy',
            'ja' => '/ja/puzzle-chess-copy',
            'fr' => '/fr/puzzle-chess-copy',
            'de' => '/de/puzzle-chess-copy',
        ],
        name: 'puzzle_chess_copy',
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        if (!$this->puzzleChessFeature->isOnForEverybody()) {
            throw $this->createNotFoundException();
        }

        $dark = $this->pageAppearance->darkSheet();

        $response = $this->render('puzzle_chess/copy.html.twig', [
            'files' => $this->offlineCopyFiles->ofEntry('puzzle_chess_copy', $dark === null ? [] : [$dark->value]),
        ]);
        $response->setPublic();
        $response->headers->addCacheControlDirective('no-cache');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
