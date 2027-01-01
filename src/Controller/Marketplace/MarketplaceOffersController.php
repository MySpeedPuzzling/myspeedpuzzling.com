<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Marketplace;

use SpeedPuzzling\Web\Component\MarketplaceListing;
use SpeedPuzzling\Web\Services\EndOfList;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Show more" on the marketplace: only the next offers, so a tap costs the same on the tenth page as on the first. The
 * component itself says which, by the filters in the address and under the same rules (MarketplaceListing::openNextOffers());
 * puzzle_load_more_controller.js puts them under the ones that are shown. 409: the page shows another list than this viewer has now
 * (signed out in another tab), so it draws its list again.
 */
final class MarketplaceOffersController extends AbstractController
{
    public function __construct(
        readonly private EndOfList $endOfList,
    ) {
    }

    // The list comes with the request: a component is not shared, a controller lives as long as the worker
    #[Route(
        path: [
            'cs' => '/marketplace-offers',
            'en' => '/en/marketplace-offers',
            'es' => '/es/marketplace-offers',
            'ja' => '/ja/marketplace-offers',
            'fr' => '/fr/marketplace-offers',
            'de' => '/de/marketplace-offers',
        ],
        name: 'marketplace_offers',
        methods: ['GET'],
    )]
    public function __invoke(Request $request, MarketplaceListing $listing): JsonResponse
    {
        $isSameList = $listing->openNextOffers($request->query->all());
        $grown = ['page' => $listing->page];

        $answer = $isSameList === false ? new JsonResponse(['grown' => $grown], Response::HTTP_CONFLICT) : new JsonResponse([
            'html' => $this->renderView('marketplace/_offers.html.twig', ['list' => $listing]),
            ...$this->endOfList->after($listing->getShownCount(), $listing->getResultCount(), MarketplaceListing::PER_PAGE, $listing->getNextOffersUrl(...)),
            'keptRows' => $listing->rowsToKeep(),
            'grown' => $grown,
        ]);
        $answer->headers->set('Cache-Control', 'private, no-store');

        return $answer;
    }
}
