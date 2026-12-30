<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Wishlist;

use SpeedPuzzling\Web\Query\GetWishListItems;
use SpeedPuzzling\Web\Services\CollectionListData;
use SpeedPuzzling\Web\Services\ResolvePuzzleListInsights;
use SpeedPuzzling\Web\Services\ResolveWishlistRows;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One's own whole wishlist as data, for its page that holds only some of the rows (docs/design-system/long-lists.md).
 * Anybody else gets an empty 404: their page has every row, it asks for nothing.
 */
final class WishlistDataController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetWishListItems $getWishListItems,
        readonly private ResolveWishlistRows $resolveWishlistRows,
        readonly private ResolvePuzzleListInsights $resolvePuzzleListInsights,
    ) {
    }

    #[Route(path: '/{_locale}/wishlist-list/{playerId}/data.json', name: 'wishlist_data', methods: ['GET'])]
    public function __invoke(string $playerId): Response
    {
        // The owner's own view of the list: never kept by a browser or anything between, nor by a search engine
        $neverKept = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow'];
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null || $player->playerId !== $playerId) {
            return new Response('', Response::HTTP_NOT_FOUND, $neverKept);
        }

        $entries = $this->getWishListItems->entriesOf($player->playerId);
        $puzzleIds = array_column($entries, 'puzzleId');

        return new JsonResponse(CollectionListData::of(
            $entries,
            $this->resolveWishlistRows->ownersFacts($player, $puzzleIds),
            $this->resolvePuzzleListInsights->forViewer($player, $puzzleIds),
        ), headers: $neverKept);
    }
}
