<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Controller\MyData\MyDataPuzzleRowController;
use SpeedPuzzling\Web\Message\AddPuzzleToCollection;
use SpeedPuzzling\Web\Query\GetPuzzleCollections;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\WishListItemRepository;
use SpeedPuzzling\Web\Results\PuzzleCollectionOverview;
use SpeedPuzzling\Web\Services\AwaitedPuzzles;
use SpeedPuzzling\Web\Services\PuzzleTogglesResponder;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\CollectionPreselection;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;
use SpeedPuzzling\Web\Value\UndoneAt;
use SpeedPuzzling\Web\Value\UndoOffer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One tap on the puzzle page's "Collection" (docs/features/puzzle-page.md "The four switches"): into the player's default
 * collection without asking, with an Undo that takes back what the add does on its own too. Another collection, a comment, a
 * whole box: collection_add.
 */
final class AddPuzzleToCollectionAtOnceController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private GetPuzzleCollections $getPuzzleCollections,
        readonly private CollectionRepository $collectionRepository,
        readonly private WishListItemRepository $wishListItemRepository,
        readonly private AwaitedPuzzles $awaitedPuzzles,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private PuzzleTogglesResponder $responder,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/kolekce/{puzzleId}/pridat-hned',
            'en' => '/en/collections/{puzzleId}/add-at-once',
            'es' => '/es/colecciones/{puzzleId}/agregar-ahora',
            'ja' => '/ja/collections/{puzzleId}/add-at-once',
            'fr' => '/fr/collections/{puzzleId}/ajouter-de-suite',
            'de' => '/de/sammlungen/{puzzleId}/sofort-hinzufuegen',
        ],
        name: 'collection_add_at_once',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $puzzleId): Response
    {
        // A puzzle a competition keeps secret answers 404 to everybody but its organisers, and takes nothing from them either
        $this->secretPuzzleAccess->assertVisible($puzzleId);
        $this->secretPuzzleAccess->assertWritableByViewer($puzzleId);

        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        $collection = $this->chosenCollection(CollectionPreselection::defaultOf($player));
        $collectionId = $collection?->id->toString();
        $collectionName = $collection->name ?? $this->translator->trans('collections.system_name');

        // The page is older than what is stored (another tab): the switch is only drawn on
        if ($this->ownedItem($player->playerId, $puzzleId) !== null) {
            return $this->responder->answer($request, $player->playerId, $puzzleId);
        }

        // What the add is going to do on its own - its Undo has to know, and afterwards nobody can tell
        $wish = $this->wishListItemRepository->findByPlayerIdAndPuzzleIdWithRemoveFlag($player->playerId, $puzzleId);
        $wishedAt = $wish?->addedAt->format(UndoneAt::FORMAT);
        $awaitedItemIds = $this->awaitedPuzzles->waitingFor($player->playerId, $puzzleId);

        $this->messageBus->dispatch(new AddPuzzleToCollection(
            playerId: $player->playerId,
            puzzleId: $puzzleId,
            collectionId: $collectionId,
            comment: null,
        ));

        $item = $this->ownedItem($player->playerId, $puzzleId);

        return $this->responder->answer(
            $request,
            $player->playerId,
            $puzzleId,
            $this->translator->trans('collections.flash.puzzle_added_to', ['%collection%' => $collectionName]),
            undo: $item === null ? null : new UndoOffer(
                $this->generateUrl('collection_add_at_once_undo', ['puzzleId' => $puzzleId]),
                $player->playerId,
                [
                    'itemId' => $item->collectionItemId,
                    'awaited' => $awaitedItemIds,
                    'wishedAt' => $wishedAt ?? '',
                    'wishId' => $wish?->id->toString() ?? '',
                ],
                toggle: 'collection',
            ),
            detailsUrl: $item === null ? null : $this->generateUrl('my_data_puzzle_row', [
                'itemId' => $item->collectionItemId,
                'context' => MyDataPuzzleRowController::CONTEXT_COLLECTION,
                'return' => $this->generateUrl('puzzle_detail', ['puzzleId' => $puzzleId]),
            ]),
        );
    }

    /**
     * The default collection may be one of puzzles the player does not (necessarily) have, or their club's: the switch says
     * "I have it", so it is the main collection then. Null = the main collection.
     */
    private function chosenCollection(string $default): null|Collection
    {
        if ($default === Collection::SYSTEM_ID) {
            return null;
        }

        $collection = $this->collectionRepository->get($default);

        return OwnedCollectionItem::in($collection->type, $collection->organization !== null) ? $collection : null;
    }

    /**
     * @phpstan-impure asked before the add and after it
     */
    private function ownedItem(string $playerId, string $puzzleId): null|PuzzleCollectionOverview
    {
        return array_find(
            $this->getPuzzleCollections->byPlayerAndPuzzle($playerId, $puzzleId),
            static fn (PuzzleCollectionOverview $item): bool => $item->isOwned,
        );
    }
}
