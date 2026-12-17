<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Query\GetCollectionItemCustomValues;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetPlayerCollections;
use SpeedPuzzling\Web\Results\CollectionItemOverview;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\ShelfLabelQrCode;
use SpeedPuzzling\Web\Value\CollectionSelection;
use SpeedPuzzling\Web\Value\StandardCustomField;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Shelf labels of the owner's collection (docs/features/collections/home-collection/README.md "Owner tools"): a print
 * page of its own - the picture, the name, brand · pieces, the EAN, the owner's "Where it is" and a QR to "Your copy".
 *
 * - GET: the whole collection (the header button, every owner). POST: the puzzles ticked on the page (the selection
 *   bar's "Print labels", members - posted without Turbo into a new tab, so the page keeps its selection).
 * - 168 labels a page (8 sheets of the small size) - a page of the largest collections is drawn in about a second;
 *   further pages are links (GET) or buttons re-posting the ticked ids (POST).
 * - Owner only - another player's collection is "not found"; never indexed, never cached.
 */
final class CollectionLabelsController extends AbstractController
{
    public const int PER_PAGE = 168;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerCollections $getPlayerCollections,
        readonly private GetCollectionItems $getCollectionItems,
        readonly private GetCollectionItemCustomValues $getCollectionItemCustomValues,
        readonly private ShelfLabelQrCode $shelfLabelQrCode,
        readonly private TranslatorInterface $translator,
        readonly private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/kolekce/{collectionId}/stitky',
            'en' => '/en/collection/{collectionId}/labels',
            'es' => '/es/coleccion/{collectionId}/etiquetas',
            'ja' => '/ja/collection/{collectionId}/labels',
            'fr' => '/fr/collection/{collectionId}/etiquettes',
            'de' => '/de/sammlung/{collectionId}/etiketten',
        ],
        name: 'collection_labels',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        $posted = $request->isMethod('POST');

        // The selection bar is the members' - the whole collection is every owner's
        if ($posted && $player->activeMembership === false) {
            throw $this->createAccessDeniedException();
        }

        $selection = CollectionSelection::fromRequest(
            $request,
            $collectionId,
            $this->getPlayerCollections->byPlayerId($player->playerId, true),
            $this->translator->trans('collections.system_name'),
        );

        if ($selection === null) {
            throw new CollectionNotFound();
        }

        // Shelf labels are for puzzles the player has (CollectionType) - the page of another list has no link here
        if ($selection->countsAsOwned() === false) {
            throw $this->createNotFoundException();
        }

        $items = $this->getCollectionItems->byCollectionAndPlayer($selection->collectionId, $player->playerId);

        if ($posted) {
            $picked = array_flip($selection->puzzleIds);
            $items = array_values(array_filter($items, static fn (CollectionItemOverview $item): bool => isset($picked[$item->puzzleId])));
        }

        $pages = max(1, (int) ceil(count($items) / self::PER_PAGE));
        $page = min($pages, max(1, $request->query->getInt('page', $request->request->getInt('page', 1))));
        $shown = array_values(array_slice($items, ($page - 1) * self::PER_PAGE, self::PER_PAGE));
        $locale = $request->getLocale();
        $labels = [];

        foreach ($shown as $item) {
            $labels[] = [
                'item' => $item,
                'qr' => $this->shelfLabelQrCode->svg($this->shelfLabelQrCode->url($item->collectionItemId, $locale)),
            ];
        }

        $response = $this->render('collections/labels.html.twig', [
            'selection' => $selection,
            'labels' => $labels,
            'where' => $this->whereItIs($shown, $player->playerId),
            'total' => count($items),
            'page' => $page,
            'pages' => $pages,
            'per_page' => self::PER_PAGE,
            'posted' => $posted,
            'back_url' => $selection->collectionId === null
                ? $this->generateUrl('system_collection_detail', ['playerId' => $player->playerId])
                : $this->generateUrl('collection_detail', ['collectionId' => $selection->collectionId]),
            'system_collection_id' => Collection::SYSTEM_ID,
        ]);

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    /**
     * The owner's own "Where it is" on the labels shown (one statement) - a label is printed without it if that fails.
     *
     * @param list<CollectionItemOverview> $items
     * @return array<string, string> keyed by collection item id
     */
    private function whereItIs(array $items, string $ownerId): array
    {
        try {
            return $this->getCollectionItemCustomValues->standardTextOnItemsOfViewer(
                StandardCustomField::WhereItIs->value,
                array_map(static fn (CollectionItemOverview $item): string => $item->collectionItemId, $items),
                $ownerId,
            );
        } catch (\Throwable $exception) {
            $this->logger->warning('"Where it is" could not be read for shelf labels - printed without it', ['exception' => $exception]);

            return [];
        }
    }
}
