<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetPlayerCollections;
use SpeedPuzzling\Web\Results\CollectionItemOverview;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionSelection;
use SpeedPuzzling\Web\Value\PuzzleSelection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The owner's collection on paper (docs/design-system/long-lists.md "Printing"): every puzzle in small rows, for a page that holds only
 * some of its rows and so cannot be printed whole.
 *
 * - POST: the puzzles the page's search and filters leave, in its order - the browser knows them, the list may have thousands.
 *   Without them (no script, nothing chosen) and by GET: the whole collection, in its own order.
 * - Owner only - another player's collection is "not found"; never indexed, never cached.
 */
final class PrintCollectionController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerCollections $getPlayerCollections,
        readonly private GetCollectionItems $getCollectionItems,
        readonly private TranslatorInterface $translator,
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
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        $selection = CollectionSelection::fromRequest(
            $request,
            $collectionId,
            $this->getPlayerCollections->byPlayerId($player->playerId, true),
            $this->translator->trans('collections.system_name'),
            // Nothing is changed
            max: PHP_INT_MAX,
        );

        if ($selection === null) {
            throw new CollectionNotFound();
        }

        $all = $this->getCollectionItems->byCollectionAndPlayer($selection->collectionId, $player->playerId);
        $items = $all;

        // Also when nothing fits the filters: that is an empty list then, not the whole one
        if ($request->request->getString(PuzzleSelection::FIELD) !== '') {
            $byPuzzle = array_column($all, null, 'puzzleId');
            $items = array_filter(array_map(static fn (string $id): null|CollectionItemOverview => $byPuzzle[$id] ?? null, $selection->puzzleIds));
        }

        $response = $this->render('collections/print.html.twig', [
            'title' => $selection->collectionName,
            'items' => $items,
            'total' => count($all),
            'back_url' => $selection->collectionId === null
                ? $this->generateUrl('system_collection_detail', ['playerId' => $player->playerId])
                : $this->generateUrl('collection_detail', ['collectionId' => $selection->collectionId]),
        ]);

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
