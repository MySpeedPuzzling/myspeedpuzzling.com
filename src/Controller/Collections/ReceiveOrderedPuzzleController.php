<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\NotPossibleOnThisList;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\FormData\CollectionPuzzleActionFormData;
use SpeedPuzzling\Web\FormType\CollectionPuzzleActionFormType;
use SpeedPuzzling\Web\Message\ReceiveOrderedPuzzle;
use SpeedPuzzling\Web\Query\GetPlayerCollections;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Services\DoneItemResponder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\SelectedPuzzlesCollectionTarget;
use SpeedPuzzling\Web\Value\CollectionOrder;
use SpeedPuzzling\Web\Value\CollectionPreselection;
use SpeedPuzzling\Web\Value\PuzzleSelection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "It arrived" on the owner's Ordered list (docs/features/collections/types-and-look.md "Done (To do, Ordered, Wishlist)"): which
 * collection of their own puzzles it goes to - the default one preselected, as in every picker - then it is added there
 * like any puzzle and finished here. Without a membership only the main collection is offered, as when adding.
 */
final class ReceiveOrderedPuzzleController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CollectionItemRepository $collectionItemRepository,
        readonly private GetPlayerCollections $getPlayerCollections,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private SelectedPuzzlesCollectionTarget $collectionTarget,
        readonly private DoneItemResponder $doneItemResponder,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws CollectionItemNotFound
     * @throws NotPossibleOnThisList
     * @throws PuzzleNotRevealedYet
     */
    #[Route(
        path: [
            'cs' => '/kolekce/polozka/{itemId}/dorazilo',
            'en' => '/en/collections/item/{itemId}/arrived',
            'es' => '/es/colecciones/elemento/{itemId}/recibido',
            'ja' => '/ja/collections/item/{itemId}/arrived',
            'fr' => '/fr/collections/element/{itemId}/arrive',
            'de' => '/de/sammlungen/eintrag/{itemId}/angekommen',
        ],
        name: 'collection_item_arrived',
        requirements: ['itemId' => Requirement::UID_RFC4122],
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $itemId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        $item = $this->collectionItemRepository->get($itemId);

        if ($item->player->id->toString() !== $player->playerId) {
            throw new CollectionItemNotFound();
        }

        $list = $item->collection;

        if ($list === null || $list->type->canArrive() === false) {
            throw new NotPossibleOnThisList();
        }

        $choices = [];
        $collections = $player->activeMembership ? $this->getPlayerCollections->byPlayerId($player->playerId, true) : [];

        // Own puzzles only, in the library's order (null = the system collection)
        foreach (CollectionOrder::withMain($collections) as $collection) {
            if ($collection === null || $collection->countsAsOwned()) {
                $choices[$collection->name ?? $this->translator->trans('collections.system_name')] = $collection->collectionId ?? Collection::SYSTEM_ID;
            }
        }

        $formData = new CollectionPuzzleActionFormData();
        $formData->collection = CollectionPreselection::pick($player, $choices);
        $form = $this->createForm(CollectionPuzzleActionFormType::class, $formData, ['collections' => $choices, 'collection_looks' => CollectionLook::pickerLooks($collections, $player)]);
        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            if ($this->isCsrfTokenValid(PuzzleSelection::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            // The disabled field of the form without a membership: whatever was sent, it goes to the main collection
            if ($player->activeMembership === false) {
                $formData->collection = Collection::SYSTEM_ID;
            }

            if ($form->isValid()) {
                // Refused before a new collection typed into the form would stay behind empty
                $this->secretPuzzleAccess->assertWritableByViewer($item->puzzle->id->toString());

                try {
                    [$targetId, $targetName] = $this->collectionTarget->resolve($formData, $player->playerId, $choices);
                    $this->messageBus->dispatch(new ReceiveOrderedPuzzle($itemId, $player->playerId, $targetId));

                    return $this->arrived($request, $list, $item->puzzle->id->toString(), $targetId, $targetName, $player->playerId);
                } catch (CollectionNotFound) {
                    // Deleted, or its type changed, while the form was open
                    $form->get('collection')->addError(new FormError($this->translator->trans('collections.flash.collection_unavailable')));
                } catch (NotPossibleOnThisList) {
                    // The typed name is one of the player's other lists
                    $form->get('collection')->addError(new FormError($this->translator->trans('collections.arrived.not_owned')));
                }
            }
        }

        $isModal = $request->headers->get('Turbo-Frame') === 'modal-frame';

        return $this->render($isModal ? 'collections/arrived_modal.html.twig' : 'collections/arrived.html.twig', [
            'form' => $form,
            'item_id' => $itemId,
            'puzzle_name' => $item->puzzle->name,
            'list_name' => $list->name,
            'collection_choices' => $choices,
            'system_collection_id' => Collection::SYSTEM_ID,
            'has_active_membership' => $player->activeMembership,
            'back_url' => $this->generateUrl('collection_detail', ['collectionId' => $list->id->toString()]),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    private function arrived(Request $request, Collection $list, string $puzzleId, null|string $targetId, string $targetName, string $playerId): Response
    {
        $message = $this->translator->trans('collections.flash.puzzle_added_to', ['%collection%' => $targetName]);

        if ($request->headers->get('Turbo-Frame') === 'modal-frame') {
            return $this->doneItemResponder->finished($list, $puzzleId, $message, $targetId === null
                ? $this->generateUrl('system_collection_detail', ['playerId' => $playerId])
                : $this->generateUrl('collection_detail', ['collectionId' => $targetId]));
        }

        $this->addFlash('success', $message);

        return $this->redirectToRoute('collection_detail', ['collectionId' => $list->id->toString()], Response::HTTP_SEE_OTHER);
    }
}
