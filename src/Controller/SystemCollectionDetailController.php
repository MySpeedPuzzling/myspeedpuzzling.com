<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetCollectionViewers;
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

final class SystemCollectionDetailController extends AbstractController
{
    public function __construct(
        readonly private OpenCollection $openCollection,
        readonly private ResolveCollectionRows $resolveCollectionRows,
        readonly private CollectionWindow $collectionWindow,
        readonly private TranslatorInterface $translator,
        readonly private GetCollectionViewers $getCollectionViewers,
        readonly private UnlistedPuzzlesInCollection $unlistedPuzzlesInCollection,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    #[Route(
        path: [
            'cs' => '/puzzle-kolekce/{playerId}',
            'en' => '/en/puzzle-collection/{playerId}',
            'es' => '/es/coleccion-puzzle/{playerId}',
            'ja' => '/ja/パズルコレクション/{playerId}',
            'fr' => '/fr/collection-puzzle/{playerId}',
            'de' => '/de/puzzle-sammlung/{playerId}',
        ],
        name: 'system_collection_detail',
    )]
    public function __invoke(Request $request, string $playerId): Response
    {
        try {
            $opened = $this->openCollection->mainOf($playerId);
        } catch (PlayerNotFound) {
            $this->addFlash('warning', $this->translator->trans('flashes.player_not_found'));

            return $this->redirectToRoute('msp_rating_ladder');
        }

        $player = $opened->owner;
        $collection = $opened->collection;

        // Public, the owner, or a viewer the owner chose - everything else is the private page (fails closed)
        if ($opened->mayBeSeen === false) {
            return $this->render('collections/private.html.twig', [
                'player' => $player,
                'collectionName' => $collection->name,
            ]);
        }

        $rows = $this->collectionWindow->rowsOf($opened, $request);
        $facts = $this->resolveCollectionRows->facts($opened, $rows->listedIds);

        $unlisted = $rows->part === 1 ? $this->unlistedPuzzlesInCollection->boxOf($opened) : null;

        $response = $this->render('collections/detail.html.twig', [
            ...$this->resolveCollectionRows->templateParameters($opened, $facts, $rows->items, ResolveCollectionRows::eventCollectionOf($request)),
            ...$rows->templateParameters($facts),
            'system_collection_id' => Collection::SYSTEM_ID,
            'unlisted' => $unlisted,
            // "Shared with 4" for the owner, "Shared with you" for a chosen viewer
            'shared_with_count' => $facts->isOwn && $collection->visibility === CollectionVisibility::Shared
                ? $this->getCollectionViewers->countOf($player->playerId, null)
                : null,
            'shared_with_you' => $facts->isOwn === false && $collection->visibility === CollectionVisibility::Shared,
        ], $rows->answer());

        if ($unlisted !== null) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
