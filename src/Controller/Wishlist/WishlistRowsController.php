<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Wishlist;

use SpeedPuzzling\Web\Query\GetWishListItems;
use SpeedPuzzling\Web\Results\WishListItemOverview;
use SpeedPuzzling\Web\Services\OpenLibraryList;
use SpeedPuzzling\Web\Services\ResolveWishlistRows;
use SpeedPuzzling\Web\Value\AskedRows;
use SpeedPuzzling\Web\Value\LibraryList;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Some rows of a wishlist, as they stand on its page (docs/design-system/long-lists.md): `ids` = puzzles, comma
 * separated. They come in the order asked; what is not on the list (any more) is left out. Somebody who may not see the page
 * gets an empty 404.
 */
final class WishlistRowsController extends AbstractController
{
    public function __construct(
        readonly private OpenLibraryList $openLibraryList,
        readonly private GetWishListItems $getWishListItems,
        readonly private ResolveWishlistRows $resolveWishlistRows,
    ) {
    }

    #[Route(path: '/{_locale}/wishlist-list/{playerId}/rows', name: 'wishlist_rows', methods: ['GET'])]
    public function __invoke(Request $request, string $playerId): Response
    {
        // The viewer's own view of the list: never kept by a browser or anything between, nor by a search engine
        $neverKept = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow'];
        $opened = $this->openLibraryList->forAnswer(LibraryList::Wishlist, $playerId);

        if ($opened === null) {
            return new Response('', Response::HTTP_NOT_FOUND, $neverKept);
        }

        $ids = AskedRows::idsOf($request, 'ids');

        if ($ids === null || $ids === [] || count($ids) > AskedRows::MOST_AT_ONCE) {
            return new Response('', Response::HTTP_BAD_REQUEST, $neverKept);
        }

        $ownerId = $opened->owner->playerId;
        $byPuzzle = array_column($this->getWishListItems->byPlayerId($ownerId, $ids), null, 'puzzleId');
        $items = array_values(array_filter(array_map(static fn (string $id): null|WishListItemOverview => $byPuzzle[$id] ?? null, $ids)));

        return $this->render(
            'wishlist/_rows_answer.html.twig',
            $this->resolveWishlistRows->templateParameters($opened, $items, $opened->isOwn() ? $this->getWishListItems->puzzleIdsOf($ownerId) : array_column($items, 'puzzleId')),
            new Response(headers: $neverKept),
        );
    }
}
