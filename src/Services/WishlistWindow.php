<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetWishListItems;
use SpeedPuzzling\Web\Results\CollectionPageRows;
use SpeedPuzzling\Web\Results\OpenedLibraryList;
use SpeedPuzzling\Web\Results\WishListItemOverview;
use Symfony\Component\HttpFoundation\Request;

/**
 * Which rows the wishlist comes with: every one, or - a big list - a part (Services\ListWindow). One switch for its owner,
 * another one for everybody else who may see it
 */
readonly final class WishlistWindow
{
    public function __construct(
        private GetWishListItems $getWishListItems,
        private ListWindow $listWindow,
        private string $wishlistWindowAudience,
        private string $visitorListsWindowAudience,
    ) {
    }

    /**
     * @return CollectionPageRows<WishListItemOverview>
     */
    public function rowsOf(OpenedLibraryList $opened, Request $request): CollectionPageRows
    {
        $ownerId = $opened->owner->playerId;

        if ($this->listWindow->isOpenFor($opened->isOwn() ? $this->wishlistWindowAudience : $this->visitorListsWindowAudience)) {
            $rows = $this->listWindow->rowsOf(
                $this->getWishListItems->puzzleIdsOf($ownerId),
                fn (array $ids): array => $this->getWishListItems->byPlayerId($ownerId, $ids),
                $request,
            );

            if ($rows !== null) {
                return $rows;
            }
        }

        $items = $this->getWishListItems->byPlayerId($ownerId);

        return new CollectionPageRows(array_column($items, 'puzzleId'), $items);
    }
}
