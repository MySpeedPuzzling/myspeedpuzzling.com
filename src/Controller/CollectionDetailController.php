<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Query\GetCollectionLibrarians;
use SpeedPuzzling\Web\Query\GetCollectionViewers;
use SpeedPuzzling\Web\Query\GetDoneCollectionItems;
use SpeedPuzzling\Web\Query\GetOrganizationAsks;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\CollectionWindow;
use SpeedPuzzling\Web\Services\OpenCollection;
use SpeedPuzzling\Web\Services\ResolveCollectionRows;
use SpeedPuzzling\Web\Services\Unlisted\UnlistedPuzzlesInCollection;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CollectionDetailController extends AbstractController
{
    public function __construct(
        readonly private OpenCollection $openCollection,
        readonly private ResolveCollectionRows $resolveCollectionRows,
        readonly private CollectionWindow $collectionWindow,
        readonly private TranslatorInterface $translator,
        readonly private GetCollectionViewers $getCollectionViewers,
        readonly private GetDoneCollectionItems $getDoneCollectionItems,
        readonly private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        readonly private GetCollectionLibrarians $getCollectionLibrarians,
        readonly private GetOrganizationAsks $getOrganizationAsks,
        readonly private CollectionAccess $collectionAccess,
        readonly private UnlistedPuzzlesInCollection $unlistedPuzzlesInCollection,
    ) {
    }

    /**
     * @throws CollectionNotFound
     */
    #[Route(
        path: [
            'cs' => '/kolekce/{collectionId}',
            'en' => '/en/collection/{collectionId}',
            'es' => '/es/coleccion/{collectionId}',
            'ja' => '/ja/コレクション/{collectionId}',
            'fr' => '/fr/collection/{collectionId}',
            'de' => '/de/sammlung/{collectionId}',
        ],
        name: 'collection_detail',
    )]
    public function __invoke(Request $request, string $collectionId): Response
    {
        try {
            $opened = $this->openCollection->byId($collectionId);
        } catch (CollectionNotFound) {
            $this->addFlash('warning', $this->translator->trans('flashes.collection_not_found'));

            return $this->redirectToRoute('msp_rating_ladder');
        }

        $player = $opened->owner;
        $collection = $opened->collection;
        $collectionId = (string) $collection->collectionId;
        $organizationId = $collection->organizationId;

        // Public, the owner, or a viewer the owner chose - everything else is the private page (fails closed)
        if ($opened->mayBeSeen === false) {
            // An organization's collection: the private page would name its holder - it is simply not there (O13)
            if ($organizationId !== null) {
                $this->addFlash('warning', $this->translator->trans('flashes.collection_not_found'));

                return $this->redirectToRoute('msp_rating_ladder');
            }

            return $this->render('collections/private.html.twig', [
                'player' => $player,
                'collectionName' => $collection->name,
            ]);
        }

        $rows = $this->collectionWindow->rowsOf($opened, $request);
        $facts = $this->resolveCollectionRows->facts($opened, $rows->listedIds);
        $viewerId = $this->collectionAccess->viewerId();

        $unlisted = $rows->part === 1 ? $this->unlistedPuzzlesInCollection->boxOf($opened) : null;

        $response = $this->render('collections/detail.html.twig', [
            ...$this->resolveCollectionRows->templateParameters($opened, $facts, $rows->items, ResolveCollectionRows::eventCollectionOf($request)),
            ...$rows->templateParameters($facts),
            // An empty To do list says "all done" - to its owner only (Component\Collections\DoneSection)
            'has_done_items' => $facts->isOwn && $rows->listedIds === [] && $collection->type?->keepsDone() === true
                && $this->getDoneCollectionItems->ofSignedInOwner($collectionId, $player->playerId) !== [],
            'system_collection_id' => Collection::SYSTEM_ID,
            'unlisted' => $unlisted,
            // "Shared with 4" for the owner, "Shared with you" for a chosen viewer
            'shared_with_count' => $facts->isOwn && $collection->visibility === CollectionVisibility::Shared
                ? $this->getCollectionViewers->countOf($player->playerId, $collectionId)
                : null,
            'shared_with_you' => $facts->isOwn === false && $facts->looksAfter === false && $collection->visibility === CollectionVisibility::Shared,
            // docs/features/collections/organization-collections.md: the team's own line about its librarians; a librarian is
            // told they are one, never who else is
            'librarian_count' => $facts->isTeam ? count($this->getCollectionLibrarians->ofCollection($collectionId)) : 0,
            // The way to the page "Lending", with how many requests wait - for the team, and a librarian who answers them (null = not)
            'lending_waiting' => $facts->looksAfter && $organizationId !== null && $viewerId !== null ? $this->getOrganizationAsks->waitingFor($organizationId, $viewerId, $facts->isTeam === false) : null,
            // Lent from here and taken off since: no card shows them, their return is recorded below the list
            'lent_off_the_list' => $facts->looksAfter && $organizationId !== null
                ? $this->getOrganizationCollectionLoans->takenOffWhileOut($organizationId, $collectionId, ResolveCollectionRows::librarianId($opened, $facts->isTeam))
                : [],
        ], $rows->answer());

        if ($unlisted !== null) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
