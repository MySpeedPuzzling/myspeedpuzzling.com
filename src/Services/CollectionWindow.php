<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Results\CollectionItemOverview;
use SpeedPuzzling\Web\Results\CollectionPageRows;
use SpeedPuzzling\Web\Results\OpenedCollection;
use Symfony\Component\HttpFoundation\Request;

/**
 * Which rows the page of a collection comes with: every one, or - a big collection, for its owner - a part (Services\ListWindow)
 */
readonly final class CollectionWindow
{
    public const int FROM = ListWindow::FROM;

    public function __construct(
        private GetCollectionItems $getCollectionItems,
        private ListWindow $listWindow,
        private string $collectionWindowAudience,
    ) {
    }

    /**
     * @return CollectionPageRows<CollectionItemOverview>
     */
    public function rowsOf(OpenedCollection $opened, Request $request): CollectionPageRows
    {
        $listId = $opened->collection->collectionId;
        $ownerId = $opened->owner->playerId;

        if ($opened->isOwn() && $this->listWindow->isOpenFor($this->collectionWindowAudience)) {
            $rows = $this->listWindow->rowsOf(
                $this->getCollectionItems->puzzleIdsOf($listId, $ownerId),
                fn (array $ids): array => $this->getCollectionItems->byCollectionAndPlayer($listId, $ownerId, $ids),
                $request,
            );

            if ($rows !== null) {
                return $rows;
            }
        }

        $items = $this->getCollectionItems->byCollectionAndPlayer($listId, $ownerId);

        return new CollectionPageRows(array_column($items, 'puzzleId'), $items);
    }
}
