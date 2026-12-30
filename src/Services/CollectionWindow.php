<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Results\CollectionItemOverview;
use SpeedPuzzling\Web\Results\CollectionPageRows;
use SpeedPuzzling\Web\Results\OpenedCollection;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Value\CollectionWindowAudience;
use SpeedPuzzling\Web\Value\ShowAll;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;

/**
 * Which rows the page of a collection comes with: every one, or - a big collection, for its owner - the first ones, while
 * assets/far_rows.js gets the list as data and the other rows when they are needed (docs/design-system/long-lists.md). Back brings
 * the rows around the reader's place instead of the first ones, with the same statements.
 */
readonly final class CollectionWindow
{
    /**
     * A row is about 44 elements and 5 KB: with 300 of them the page has some 13,000 elements and 1.5 MB, and a phone begins to
     * feel it. Below that the page needs no second request, prints whole, and the browser's own search finds every row.
     */
    public const int FROM = 300;

    public function __construct(
        private GetCollectionItems $getCollectionItems,
        private RequestedKeptRows $requestedKeptRows,
        private Security $security,
        private string $collectionWindowAudience,
    ) {
    }

    public function rowsOf(OpenedCollection $opened, Request $request): CollectionPageRows
    {
        $listId = $opened->collection->collectionId;
        $ownerId = $opened->owner->playerId;

        if ($opened->isOwn() && $this->isOpen()) {
            $ids = $this->getCollectionItems->puzzleIdsOf($listId, $ownerId);

            if (count($ids) >= self::FROM) {
                $parts = (int) ceil(count($ids) / ShowAll::ROWS_IN_THE_PAGE);
                $part = min($parts, max(1, $request->query->getInt('part', 1)));
                $around = $part === 1 ? $this->requestedKeptRows->aroundPlace() : null;
                // What has left the list since is left out, the others stand around the place all the same
                $kept = array_values(array_intersect($around->puzzleIds ?? [], $ids));

                if ($around !== null && $kept !== []) {
                    $byPuzzle = array_column($this->getCollectionItems->byCollectionAndPlayer($listId, $ownerId, $kept), null, 'puzzleId');

                    return new CollectionPageRows(
                        listedIds: $ids,
                        items: array_values(array_filter(array_map(static fn (string $id): null|CollectionItemOverview => $byPuzzle[$id] ?? null, $kept))),
                        fetchesRows: true,
                        parts: $parts,
                        around: $around,
                    );
                }

                return new CollectionPageRows(
                    listedIds: $ids,
                    items: $this->getCollectionItems->byCollectionAndPlayer($listId, $ownerId, array_slice($ids, ($part - 1) * ShowAll::ROWS_IN_THE_PAGE, ShowAll::ROWS_IN_THE_PAGE)),
                    fetchesRows: $part === 1,
                    part: $part,
                    parts: $parts,
                );
            }
        }

        $items = $this->getCollectionItems->byCollectionAndPlayer($listId, $ownerId);

        return new CollectionPageRows(array_column($items, 'puzzleId'), $items);
    }

    private function isOpen(): bool
    {
        return match (CollectionWindowAudience::fromSetting($this->collectionWindowAudience)) {
            CollectionWindowAudience::Nobody => false,
            CollectionWindowAudience::Admins => $this->security->isGranted(AdminAccessVoter::ADMIN_ACCESS),
            CollectionWindowAudience::Everybody => true,
        };
    }
}
