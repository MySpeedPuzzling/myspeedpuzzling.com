<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetWishListItems;
use SpeedPuzzling\Web\Results\CollectionPageRows;
use SpeedPuzzling\Web\Results\WishListItemOverview;
use Symfony\Component\HttpFoundation\Request;

/**
 * Which rows the wishlist comes with: every one, or - a big list, for its owner - a part (Services\ListWindow)
 */
readonly final class WishlistWindow
{
    public function __construct(
        private GetWishListItems $getWishListItems,
        private ListWindow $listWindow,
        private string $wishlistWindowAudience,
    ) {
    }

    /**
     * @return CollectionPageRows<WishListItemOverview>
     */
    public function rowsOf(string $ownerId, bool $isOwn, Request $request): CollectionPageRows
    {
        if ($isOwn && $this->listWindow->isOpenFor($this->wishlistWindowAudience)) {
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
