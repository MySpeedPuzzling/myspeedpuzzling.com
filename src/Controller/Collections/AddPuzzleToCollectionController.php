<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Results\PuzzleBoxView;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\WholeBox;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Exceptions\CollectionAlreadyExists;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\FormData\CollectionPuzzleActionFormData;
use SpeedPuzzling\Web\FormType\CollectionPuzzleActionFormType;
use SpeedPuzzling\Web\Message\AddPuzzleToCollection;
use SpeedPuzzling\Web\Message\CreateCollection;
use SpeedPuzzling\Web\Controller\MyData\MyDataPuzzleRowController;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetCollectionsSharedWithViewer;
use SpeedPuzzling\Web\Query\GetPlayerCollections;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Query\GetWishListItems;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Results\AddableSharedCollection;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionOrder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;
use SpeedPuzzling\Web\Value\CollectionPreselection;

final class AddPuzzleToCollectionController extends AbstractController
{
    public function __construct(
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private GetPlayerCollections $getPlayerCollections,
        readonly private CollectionItemRepository $collectionItemRepository,
        readonly private GetWishListItems $getWishListItems,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private GetCollectionItems $getCollectionItems,
        readonly private GetCollectionsSharedWithViewer $getCollectionsSharedWithViewer,
        readonly private CollectionAccess $collectionAccess,
        readonly private WholeBox $wholeBox,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/kolekce/{puzzleId}/pridat',
            'en' => '/en/collections/{puzzleId}/add',
            'es' => '/es/colecciones/{puzzleId}/agregar',
            'ja' => '/ja/collections/{puzzleId}/add',
            'fr' => '/fr/collections/{puzzleId}/ajouter',
            'de' => '/de/sammlungen/{puzzleId}/hinzufuegen',
        ],
        name: 'collection_add',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(
        Request $request,
        string $puzzleId,
    ): Response {
        // A puzzle a competition keeps secret answers 404 to everybody but its organisers (SecretPuzzleAccess)
        $this->secretPuzzleAccess->assertVisible($puzzleId);

        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        $puzzle = $this->getPuzzleOverview->byId($puzzleId);

        $hasActiveMembership = $loggedPlayer->activeMembership;

        // Get available collections for this puzzle (excluding ones puzzle is already in)
        // Without a membership only the main one, the form type refuses another
        $collections = $hasActiveMembership ? $this->getPlayerCollections->byPlayerId($loggedPlayer->playerId, true) : [];
        // A list that has it only as finished offers itself again: adding it once more opens it (AddPuzzleToCollectionHandler)
        $existingCollectionItems = array_filter(
            $this->collectionItemRepository->findByPlayerAndPuzzle($loggedPlayer->playerId, $puzzleId),
            static fn (CollectionItem $item): bool => $item->isOpen(),
        );
        $existingCollectionIds = array_map(
            fn($item) => $item->collection?->id->toString(),
            $existingCollectionItems,
        );

        // A puzzle from a box with several: a collection holding this puzzle but not the whole box stays on offer
        $boxes = $this->wholeBox->offeredWith($puzzleId);
        $boxId = $request->isMethod('POST') ? $request->request->getString('box') : $request->query->getString('box');
        $holdingThisPuzzle = $existingCollectionIds;
        // Collection (or Collection::SYSTEM_ID) with this puzzle => the box it still misses something of
        $restOfBox = [];

        if ($boxes !== []) {
            $statuses = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer->playerId);

            foreach ($holdingThisPuzzle as $id) {
                $box = WholeBox::firstNotAllIn($boxes, $statuses, $id ?? Collection::SYSTEM_ID);

                if ($box !== null) {
                    $restOfBox[$id ?? Collection::SYSTEM_ID] = $box;
                }
            }

            $existingCollectionIds = array_values(array_filter(
                $existingCollectionIds,
                static fn (null|string $id): bool => isset($restOfBox[$id ?? Collection::SYSTEM_ID]) === false,
            ));
        }

        $collectionChoices = $this->buildAvailableCollectionChoices(
            $collections,
            $existingCollectionIds,
        );

        $hasAvailableCollections = count($collectionChoices) > 0;

        $formData = new CollectionPuzzleActionFormData();

        // Set default collection to system collection for users without membership
        if ($hasActiveMembership === false) {
            $formData->collection = Collection::SYSTEM_ID;
        } else {
            // The member's default collection, else the system one (CollectionPreselection); a submitted value
            // replaces it in handleRequest() below
            $formData->collection = CollectionPreselection::pick($loggedPlayer, $collectionChoices);
        }

        $form = $this->createForm(CollectionPuzzleActionFormType::class, $formData, [
            'collections' => $collectionChoices,
            'collection_looks' => CollectionLook::pickerLooks($collections, $loggedPlayer),
            'has_active_membership' => $hasActiveMembership,
        ]);
        $form->handleRequest($request);

        // Handle POST - add to collection
        if ($form->isSubmitted() && $form->isValid()) {
            // Refused before anything is created - a new collection typed into the form must not stay behind empty
            // (a secret competition puzzle takes nothing personal before its reveal, SecretPuzzleAccess)
            $this->secretPuzzleAccess->assertWritableByViewer($puzzleId);

            /** @var CollectionPuzzleActionFormData $formData */
            $formData = $form->getData();

            $collectionId = $formData->collection;

            // The toast names the collection the puzzle went to (a typed name = a new collection, or the existing one of that name)
            $collectionName = $collectionId === null ? false : array_search($collectionId, $collectionChoices, true);
            $collectionName = $collectionName === false ? (string) $collectionId : (string) $collectionName;

            // Convert system collection placeholder back to null
            if ($collectionId === Collection::SYSTEM_ID) {
                $collectionId = null;
            }

            $box = WholeBox::chosen($boxes, $boxId);

            // Check if wishlist item should be removed BEFORE adding to collection
            // (because the event handler will remove it after add)
            $leavingWishlist = array_values(array_filter(
                $box === null ? [$puzzleId] : $box->puzzleIds(),
                fn (string $id): bool => $this->getWishListItems->shouldRemoveOnCollectionAdd($loggedPlayer->playerId, $id),
            ));

            // Check if we need to create a new collection
            if ($collectionId !== null && Uuid::isValid($collectionId) === false) {
                // Generate new UUID for the collection
                $newCollectionId = Uuid::uuid7()->toString();

                try {
                    // Create the collection first
                    $this->messageBus->dispatch(new CreateCollection(
                        collectionId: $newCollectionId,
                        playerId: $loggedPlayer->playerId,
                        name: $collectionId,
                        description: $formData->collectionDescription,
                        visibility: $formData->collectionVisibility,
                    ));

                    // Use the new collection ID for adding the puzzle
                    $collectionId = $newCollectionId;
                } catch (HandlerFailedException $exception) {
                    $realException = $exception->getPrevious();
                    if ($realException instanceof CollectionAlreadyExists) {
                        // Use the existing collection ID instead
                        $collectionId = $realException->collectionId;
                    } else {
                        // Re-throw if it's a different exception
                        throw $exception;
                    }
                }
            }

            // Offered only because the rest of the box is missing there: "Just this puzzle" has nothing to add
            $message = $this->translator->trans(
                $box === null && in_array($collectionId, $holdingThisPuzzle, true) ? 'collections.flash.puzzle_already_in' : 'collections.flash.puzzle_added_to',
                ['%collection%' => $collectionName],
            );

            try {
                if ($box === null) {
                    $this->messageBus->dispatch(new AddPuzzleToCollection(
                        playerId: $loggedPlayer->playerId,
                        puzzleId: $puzzleId,
                        collectionId: $collectionId,
                        comment: $formData->comment,
                    ));
                    // Read above, before this puzzle was in - what is drawn below asks again
                    $this->getUserPuzzleStatuses->reset();
                    $addedIds = in_array($collectionId, $holdingThisPuzzle, true) ? [] : [$puzzleId];
                } else {
                    $added = $this->wholeBox->addToCollection($loggedPlayer->playerId, $box, $collectionId, $formData->comment);
                    $addedIds = $added->puzzleIds;
                    $message = trim($this->translator->trans('collections.flash.box_added_to', ['%count%' => $added->count(), '%collection%' => $collectionName])
                        . ($added->count() > 0 && $added->alreadyThere > 0 ? ' ' . $this->translator->trans('collection_selection.done.already_there', ['%count%' => $added->alreadyThere]) : ''));
                }
            } catch (CollectionNotFound) {
                // The chosen collection was deleted while this form was open
                // (another tab, another device).
                return $this->notAdded($request, $puzzleId, $this->translator->trans('collections.flash.collection_unavailable'));
            }

            if (self::answersWithStream($request)) {
                $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                $context = $request->request->getString('context', 'detail');

                // The rest of a box went into the very collection the page shows: new cards, one of them the box's
                if ($context === 'collection-detail' && $addedIds !== [] && $request->request->getString('collection_id') === ($collectionId ?? Collection::SYSTEM_ID)) {
                    $this->addFlash('success', $message);

                    return $this->render('collections/_refresh_stream.html.twig');
                }

                $puzzleStatuses = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer->playerId);

                // "Add details": the new item's "Your copy" in the modal - its save closes the modal and toasts
                // (docs/features/collections/home-collection/README.md "Your copy")
                // One puzzle only: a whole box has no single copy to describe
                $addedItem = $box !== null ? null : $this->getCollectionItems->getByPuzzleIdAndPlayerId($puzzleId, $loggedPlayer->playerId, $collectionId);

                $templateParams = [
                    'puzzle_id' => $puzzleId,
                    'puzzle_statuses' => $puzzleStatuses,
                    'message' => $message,
                    'context' => $context,
                    'details_url' => $addedItem === null ? null : $this->generateUrl('my_data_puzzle_row', [
                        'itemId' => $addedItem->collectionItemId,
                        'context' => MyDataPuzzleRowController::CONTEXT_COLLECTION,
                        'return' => $this->generateUrl('puzzle_detail', ['puzzleId' => $puzzleId]),
                    ]),
                ];

                // For list context (from wishlist page), pass whether item was removed and fetch remaining count
                if ($context === 'list') {
                    // Put on a list of puzzles the player does not (necessarily) have, it is still a wish
                    $leavingWishlist = array_values(array_intersect($leavingWishlist, $addedIds, $puzzleStatuses->collection));
                    $templateParams['leaving_wishlist'] = $leavingWishlist;

                    if ($leavingWishlist !== []) {
                        $templateParams['remaining_count'] = $this->getWishListItems->countByPlayerId($loggedPlayer->playerId);
                    }
                }

                return $this->render('collections/_stream.html.twig', $templateParams);
            }

            // The full page: redirect with flash message
            $this->addFlash('success', $message);

            return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId]);
        }

        // The one-tap button has no form to come back to, it only ever sends the main collection
        if (
            $form->isSubmitted()
            && $hasActiveMembership === false
            && $form->get('collection')->getErrors()->count() > 0
            && self::answersWithStream($request)
            && $request->headers->get('Turbo-Frame') !== 'modal-frame'
        ) {
            return $this->notAdded($request, $puzzleId, $this->translator->trans('collections.membership_required.toast'));
        }

        // The modal/form: to fill in, or refused with everything still in it
        $templateParams = [
            'puzzle' => $puzzle,
            'form' => $form,
            'has_active_membership' => $hasActiveMembership,
            'has_available_collections' => $hasAvailableCollections,
            'system_collection_id' => Collection::SYSTEM_ID,
            'collection_choices' => $collectionChoices,
            'puzzle_id' => $puzzleId,
            'boxes' => $boxes,
            // From the box's own page, or while the picked collection has this very puzzle already: the box is meant
            // (puzzle_collection_form_controller.js follows another pick)
            'chosen_box' => WholeBox::chosen($boxes, $boxId)
                ?? ($form->isSubmitted() || $formData->collection === null ? null : $restOfBox[$formData->collection] ?? null),
            'rest_of_box' => array_map(static fn (PuzzleBoxView $box): string => $box->boxId, $restOfBox),
            'open_collection_id' => $request->isMethod('POST') ? $request->request->getString('collection_id') : $request->query->getString('collection_id'),
            'context' => $request->isMethod('POST') ? $request->request->getString('context', 'detail') : $request->query->getString('context', 'detail'),
            // Other people's collections they may add to: apart from the form, so never a choice of their own picker
            'shared_collections' => $this->sharedCollectionsFor($loggedPlayer->playerId, $puzzleId),
        ];

        // Turbo Frame request - return frame content only
        if ($request->headers->get('Turbo-Frame') === 'modal-frame') {
            return $this->render('collections/modal.html.twig', $templateParams);
        }

        // Non-Turbo request: return full page for progressive enhancement
        return $this->render('collections/add.html.twig', $templateParams);
    }

    /**
     * @return list<AddableSharedCollection>
     */
    private function sharedCollectionsFor(string $playerId, string $puzzleId): array
    {
        $collections = $this->getCollectionsSharedWithViewer->addableFor($playerId, $puzzleId);

        if ($collections !== []) {
            $this->collectionAccess->noteSharedCollectionShown();
        }

        return $collections;
    }

    /**
     * The window, and the one-tap button of the page after a saved result (components/AddToCollectionCta.html.twig), which
     * is replaced where it stands. Turbo asks for a stream on every form, and the full page answered with one stays on its
     * filled-in form (.claude/rules/frontend.md) - it is redirected.
     */
    private static function answersWithStream(Request $request): bool
    {
        return TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()
            && ($request->headers->get('Turbo-Frame') === 'modal-frame' || $request->request->getString('context') === 'recap');
    }

    /**
     * Nothing was added: say so where the visitor is. A redirect answered into the modal frame
     * would only close the modal silently, so the window gets a warning toast instead.
     */
    private function notAdded(Request $request, string $puzzleId, string $message): Response
    {
        if (self::answersWithStream($request)) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('collections/_not_added_stream.html.twig', [
                'message' => $message,
            ]);
        }

        $this->addFlash('warning', $message);

        return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId]);
    }

    /**
     * @param array<CollectionOverview> $collections
     * @param array<null|string> $existingCollectionIds
     * @return array<string, null|string>
     */
    private function buildAvailableCollectionChoices(
        array $collections,
        array $existingCollectionIds,
    ): array {
        $choices = [];

        // Those that don't already contain the puzzle, in the library's order (null = the system collection)
        foreach (CollectionOrder::withMain($collections) as $collection) {
            if (in_array($collection?->collectionId, $existingCollectionIds, true) === false) {
                $choices[$collection->name ?? $this->translator->trans('collections.system_name')] = $collection->collectionId ?? Collection::SYSTEM_ID;
            }
        }

        return $choices;
    }
}
