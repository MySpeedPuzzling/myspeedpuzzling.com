<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Results\CollectionListEntry;
use SpeedPuzzling\Web\Services\CollectionListData;
use SpeedPuzzling\Web\Services\OpenCollection;
use SpeedPuzzling\Web\Services\ResolveCollectionRows;
use SpeedPuzzling\Web\Services\ResolvePuzzleListInsights;
use SpeedPuzzling\Web\Services\WhoAddedPuzzles;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A whole collection as data, for its page that holds only some of the rows (docs/design-system/long-lists.md). Whoever may not
 * open the page gets an empty 404, whatever the reason.
 */
final class CollectionListDataController
{
    public function __construct(
        readonly private OpenCollection $openCollection,
        readonly private GetCollectionItems $getCollectionItems,
        readonly private ResolveCollectionRows $resolveCollectionRows,
        readonly private ResolvePuzzleListInsights $resolvePuzzleListInsights,
        readonly private WhoAddedPuzzles $whoAddedPuzzles,
    ) {
    }

    #[Route(path: '/{_locale}/collection-list/{collectionId}/data.json', name: 'collection_list_data', methods: ['GET'])]
    #[Route(path: '/{_locale}/main-collection-list/{playerId}/data.json', name: 'main_collection_list_data', methods: ['GET'])]
    public function __invoke(null|string $collectionId = null, null|string $playerId = null): Response
    {
        // The viewer's own view of the list: never kept by a browser or anything between. Its address stands in the page, and no
        // search engine keeps it either
        $neverKept = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow'];
        $opened = $this->openCollection->forAnswer($collectionId, $playerId);

        if ($opened === null) {
            return new Response('', Response::HTTP_NOT_FOUND, $neverKept);
        }

        $entries = $this->getCollectionItems->entriesOf($opened->collection->collectionId, $opened->owner->playerId, withComments: $opened->isOwn());
        $puzzleIds = array_column($entries, 'puzzleId');
        $collection = $opened->collection;
        $whoAdded = array_any($entries, static fn (CollectionListEntry $entry): bool => $entry->addedItemId !== null)
            ? $this->whoAddedPuzzles->inCollection($opened->owner->playerId, $collection->collectionId, $collection->visibility, $collection->organizationId)
            : [];

        return new JsonResponse(CollectionListData::of(
            $entries,
            $this->resolveCollectionRows->facts($opened, $puzzleIds),
            $this->resolvePuzzleListInsights->forViewer($opened->viewer, $puzzleIds),
            $whoAdded,
        ), headers: $neverKept);
    }
}
