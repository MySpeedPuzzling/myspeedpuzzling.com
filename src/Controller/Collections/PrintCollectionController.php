<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Results\CollectionItemOverview;
use SpeedPuzzling\Web\Services\OpenCollection;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PuzzleSelection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A collection on paper (docs/design-system/long-lists.md "Printing"): the page of a big one holds only some of its rows, so a
 * browser cannot print it.
 *
 * - POST: the puzzles the page's search and filters leave, in its order - the browser knows them, the list may have thousands.
 *   Without them (no script, nothing chosen) and by GET: the whole collection, in its own order.
 * - For whoever may see the collection (OpenCollection), to anybody else it is "not found"; the owner's comments are on the
 *   owner's paper alone. Never indexed, never cached.
 */
final class PrintCollectionController extends AbstractController
{
    public function __construct(
        readonly private OpenCollection $openCollection,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetCollectionItems $getCollectionItems,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/kolekce/{collectionId}/tisk',
            'en' => '/en/collection/{collectionId}/print',
            'es' => '/es/coleccion/{collectionId}/imprimir',
            'ja' => '/ja/collection/{collectionId}/print',
            'fr' => '/fr/collection/{collectionId}/imprimer',
            'de' => '/de/sammlung/{collectionId}/drucken',
        ],
        name: 'collection_print',
        methods: ['GET', 'POST'],
    )]
    #[Route(path: '/{_locale}/main-collection-print/{playerId}', name: 'main_collection_print', methods: ['GET', 'POST'])]
    public function __invoke(Request $request, null|string $collectionId = null, null|string $playerId = null): Response
    {
        // One's own main collection, from a page that was open since before it had an address of its owner
        if ($collectionId === Collection::SYSTEM_ID) {
            $collectionId = null;
            $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        }

        $opened = $this->openCollection->forAnswer($collectionId, $playerId) ?? throw new CollectionNotFound();
        $listId = $opened->collection->collectionId;
        $ownerId = $opened->owner->playerId;

        $all = $this->getCollectionItems->byCollectionAndPlayer($listId, $ownerId);
        $items = $all;

        // Also when nothing fits the filters: that is an empty list then, not the whole one
        if ($request->request->getString(PuzzleSelection::FIELD) !== '') {
            $byPuzzle = array_column($all, null, 'puzzleId');
            $items = array_filter(array_map(
                static fn (string $id): null|CollectionItemOverview => $byPuzzle[$id] ?? null,
                PuzzleSelection::fromRequest($request, PHP_INT_MAX)->puzzleIds,
            ));
        }

        return $this->render('collections/print.html.twig', [
            'title' => $opened->collection->name,
            'items' => $items,
            'total' => count($all),
            'back_url' => $listId === null
                ? $this->generateUrl('system_collection_detail', ['playerId' => $ownerId])
                : $this->generateUrl('collection_detail', ['collectionId' => $listId]),
            'with_comments' => $opened->isOwn(),
            'with_copies' => $opened->collection->type?->countsAsOwned() !== false,
        ], new Response(headers: ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']));
    }
}
