<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleReport;

use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Query\FindPuzzlesByScannedEan;
use SpeedPuzzling\Web\Value\PiecesRange;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Puzzles by name or barcode as tiles to tick, for the "Same box" tab, "Suggest a change" of a box (`suggest`) and the moderators' box pages (`labels`).
 */
final class SameBoxSearchController extends AbstractController
{
    private const int LIMIT = 12;

    public function __construct(
        private readonly SearchPuzzle $searchPuzzle,
        private readonly FindPuzzlesByScannedEan $findPuzzlesByScannedEan,
    ) {
    }

    #[Route(path: '/{_locale}/same-box-search', name: 'puzzle_same_box_search', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $search = trim($request->query->getString('q'));
        $puzzles = [];

        if (preg_match('/^[\d\s-]{7,}$/', $search) === 1) {
            $puzzles = $this->findPuzzlesByScannedEan->byEan((string) preg_replace('/\D/', '', $search))->puzzles;
        } elseif (mb_strlen($search) >= 2) {
            $puzzles = $this->searchPuzzle->byUserInput(null, $search, PiecesRange::any(), null, limit: self::LIMIT);
        }

        return $this->render('puzzle-report/_same_box_results.html.twig', [
            'puzzles' => array_slice($puzzles, 0, 60),
            'labels' => $request->query->getBoolean('labels'),
            'suggest' => $request->query->getBoolean('suggest'),
        ]);
    }
}
