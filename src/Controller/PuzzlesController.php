<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Component\PuzzleSearch;
use SpeedPuzzling\Web\Services\CatalogueNumbersProvider;
use SpeedPuzzling\Web\Services\CatalogueStatsProvider;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PuzzlesController extends AbstractController
{
    public function __construct(
        readonly private CatalogueStatsProvider $catalogueStatsProvider,
        readonly private CatalogueNumbersProvider $catalogueNumbersProvider,
        readonly private RequestedKeptRows $requestedKeptRows,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle',
            'en' => '/en/puzzle',
            'es' => '/es/puzzles',
            'ja' => '/ja/パズル',
            'fr' => '/fr/puzzle',
            'de' => '/de/puzzle',
        ],
        name: 'puzzles',
    )]
    public function __invoke(Request $request): Response
    {
        // Under the list, for guests only: the database in numbers and plain links into the catalogue hubs (both
        // cached). A signed-in player knows the site - the starting view is enough for them (Jan 2026-12-08).
        $guest = $this->getUser() === null;

        return $this->render('puzzles.html.twig', [
            'catalogue' => $guest ? $this->catalogueNumbersProvider->numbers() : null,
            'popular_brands' => $guest ? $this->catalogueStatsProvider->mostPopularBrands() : [],
            'allowed_pieces' => PiecesPuzzlesController::ALLOWED_PIECES,
            // A filter or a search in the address: the page first, its list right after it. Not on Back, whose old place
            // has to be in the first answer (assets/kept_rows.js)
            'list_comes_later' => array_diff($request->query->keys(), ['period']) !== []
                && $this->requestedKeptRows->of(PuzzleSearch::REMEMBERED_AS) === null,
        ]);
    }
}
