<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Wishlist;

use SpeedPuzzling\Web\Query\GetWishListItems;
use SpeedPuzzling\Web\Services\CollectionListData;
use SpeedPuzzling\Web\Services\OpenLibraryList;
use SpeedPuzzling\Web\Services\ResolvePuzzleListInsights;
use SpeedPuzzling\Web\Services\ResolveWishlistRows;
use SpeedPuzzling\Web\Value\LibraryList;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The whole wishlist as data, for its page that holds only some of the rows (docs/design-system/long-lists.md).
 * It says what the rows say to the same viewer; somebody who may not see the page gets an empty 404.
 */
final class WishlistDataController
{
    public function __construct(
        readonly private OpenLibraryList $openLibraryList,
        readonly private GetWishListItems $getWishListItems,
        readonly private ResolveWishlistRows $resolveWishlistRows,
        readonly private ResolvePuzzleListInsights $resolvePuzzleListInsights,
    ) {
    }

    #[Route(path: '/{_locale}/wishlist-list/{playerId}/data.json', name: 'wishlist_data', methods: ['GET'])]
    public function __invoke(string $playerId): Response
    {
        // The viewer's own view of the list: never kept by a browser or anything between, nor by a search engine
        $neverKept = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow'];
        $opened = $this->openLibraryList->forAnswer(LibraryList::Wishlist, $playerId);

        if ($opened === null) {
            return new Response('', Response::HTTP_NOT_FOUND, $neverKept);
        }

        $entries = $this->getWishListItems->entriesOf($opened->owner->playerId);
        $puzzleIds = array_column($entries, 'puzzleId');

        return new JsonResponse(CollectionListData::of(
            $entries,
            $this->resolveWishlistRows->facts($opened, $puzzleIds),
            $this->resolvePuzzleListInsights->forViewer($opened->viewer, $puzzleIds),
        ), headers: $neverKept);
    }
}
