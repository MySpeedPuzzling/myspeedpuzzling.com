<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\SellSwap;

use SpeedPuzzling\Web\FormData\MarkAsSoldSwappedFormData;
use SpeedPuzzling\Web\FormType\MarkAsSoldSwappedFormType;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\MarkPuzzleAsSoldOrSwapped;
use SpeedPuzzling\Web\Query\GetBorrowRequests;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetConversationPartnersForListing;
use SpeedPuzzling\Web\Query\GetFavoritePlayers;
use SpeedPuzzling\Web\Query\GetOfferedBoxes;
use SpeedPuzzling\Web\Query\GetPlayerCollections;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Query\GetUnsolvedPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Repository\SellSwapListItemBoxPuzzleRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Results\PreviouslyOwned\SaleAtHome;
use SpeedPuzzling\Web\Services\WholeBoxOfferAnswer;
use SpeedPuzzling\Web\Value\HowPuzzleLeft;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Services\GoneListingAnswer;
use SpeedPuzzling\Web\Services\PlayerCodeField;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

final class MarkAsSoldSwappedController extends AbstractController
{
    public function __construct(
        readonly private SellSwapListItemRepository $sellSwapListItemRepository,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private GoneListingAnswer $goneListingAnswer,
        readonly private PlayerCodeField $playerCodeField,
        readonly private GetFavoritePlayers $getFavoritePlayers,
        readonly private GetConversationPartnersForListing $getConversationPartnersForListing,
        readonly private GetCollectionItems $getCollectionItems,
        readonly private GetSellSwapListItems $getSellSwapListItems,
        readonly private GetUnsolvedPuzzles $getUnsolvedPuzzles,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private GetPlayerCollections $getPlayerCollections,
        readonly private GetBorrowRequests $getBorrowRequests,
        readonly private GetOfferedBoxes $getOfferedBoxes,
        readonly private SellSwapListItemBoxPuzzleRepository $boxPuzzleRepository,
        readonly private WholeBoxOfferAnswer $wholeBoxOfferAnswer,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/prodat-vymenit/{itemId}/prodano',
            'en' => '/en/sell-swap/{itemId}/mark-sold',
            'es' => '/es/vender-intercambiar/{itemId}/vendido',
            'ja' => '/ja/sell-swap/{itemId}/mark-sold',
            'fr' => '/fr/vendre-echanger/{itemId}/vendu',
            'de' => '/de/verkaufen-tauschen/{itemId}/verkauft',
        ],
        name: 'sellswap_mark_sold',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(
        Request $request,
        string $itemId,
    ): Response {
        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        try {
            $sellSwapListItem = $this->sellSwapListItemRepository->get($itemId);
        } catch (SellSwapListItemNotFound $exception) {
            if ($request->isMethod('POST') === false && GoneListingAnswer::isWindow($request) === false) {
                throw $exception;
            }

            return $this->goneListingAnswer->respond($request, $loggedPlayer->playerId);
        }
        $puzzleId = $sellSwapListItem->puzzle->id->toString();
        $boxName = $sellSwapListItem->boxName;

        // Verify ownership
        if ($sellSwapListItem->player->id->toString() !== $loggedPlayer->playerId) {
            throw $this->createAccessDeniedException();
        }

        $formData = new MarkAsSoldSwappedFormData();
        // Whom it was kept for by name is mostly who takes it
        $formData->buyerInput = $sellSwapListItem->reservedForName;
        $form = $this->createForm(MarkAsSoldSwappedFormType::class, $formData);
        $form->handleRequest($request);
        $this->playerCodeField->refuseUnknownCode($form->get('buyerInput'));

        // Handle POST - mark as sold/swapped
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var MarkAsSoldSwappedFormData $formData */
            $formData = $form->getData();

            try {
                $envelope = $this->messageBus->dispatch(new MarkPuzzleAsSoldOrSwapped(
                    sellSwapListItemId: $itemId,
                    playerId: $loggedPlayer->playerId,
                    buyerInput: $formData->buyerInput,
                    // "Also remove it from my collection" - only on the form when one copy is owned; absent = on
                    keepInCollection: $request->request->getString('remove_from_collection', '1') === '0',
                    howForBoth: HowPuzzleLeft::tryFrom($request->request->getString('how')),
                    soldListId: $this->chosenSoldList($request, $loggedPlayer->activeMembership),
                ));
            } catch (SellSwapListItemNotFound) {
                // The listing was already sold, swapped or removed elsewhere.
                return $this->goneListingAnswer->respond($request, $loggedPlayer->playerId);
            }

            $atHome = $envelope->last(HandledStamp::class)?->getResult();
            $atHome = $atHome instanceof SaleAtHome ? $atHome : new SaleAtHome(SaleAtHome::NOT_OWNED);
            $message = $this->translator->trans($atHome->words(), ['%count%' => $atHome->copiesLeft]);

            // Check if this is a Turbo request
            // A stream only for the modal: Turbo 8 asks for streams on every form, and a full-page form answered
            // with a 200 stream stays on its own page (.claude/rules/frontend.md) - it is redirected below
            if ($request->headers->get('Turbo-Frame') === 'modal-frame' && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
                $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                $context = $request->request->getString('context', 'detail');

                if (WholeBoxOfferAnswer::isFor($boxName, $context)) {
                    return $this->wholeBoxOfferAnswer->respond($message);
                }

                $templateParams = [
                    'item_id' => $itemId,
                    'puzzle_id' => $puzzleId,
                    'message' => $message,
                    'context' => $context,
                    'puzzle_stays' => $atHome->puzzleStays(),
                ];

                if ($context === 'collection-detail') {
                    $collectionId = $request->request->getString('collection_id');
                    $collectionIdForQuery = ($collectionId !== '' && $collectionId !== '__system_collection__') ? $collectionId : null;

                    // Still on this page - one copy less, kept, or the page is a list a sale does not touch (To do, just
                    // a list …): the card is shown again with its copies and without the listing
                    $templateParams['item'] = $this->getCollectionItems->getByPuzzleIdAndPlayerId(
                        $puzzleId,
                        $loggedPlayer->playerId,
                        $collectionIdForQuery,
                    );
                    $templateParams['collection_id'] = $collectionId;

                    if ($templateParams['item'] !== null) {
                        $templateParams['puzzle_statuses'] = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer->playerId);
                    } else {
                        // Gone from it, or never there (an item of another collection lost the copy): the card goes
                        $templateParams['remaining_count'] = $this->getCollectionItems->countByCollectionAndPlayer(
                            $collectionIdForQuery,
                            $loggedPlayer->playerId,
                        );
                    }
                } elseif ($atHome->puzzleStays() && $context === 'unsolved-detail') {
                    $templateParams['item'] = $this->getUnsolvedPuzzles->byPuzzleIdAndPlayerId($puzzleId, $loggedPlayer->playerId);
                    $templateParams['puzzle_statuses'] = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer->playerId);

                    if ($templateParams['item'] === null) {
                        $templateParams['remaining_count'] = $this->getUnsolvedPuzzles->countByPlayerId($loggedPlayer->playerId);
                    }
                } elseif ($context === 'unsolved-detail') {
                    // For unsolved-detail context: remove the card and update count
                    // When puzzle is marked as sold, user no longer owns it
                    $templateParams['remaining_count'] = $this->getUnsolvedPuzzles->countByPlayerId($loggedPlayer->playerId);
                } elseif ($context === 'solved-detail') {
                    // For solved-detail context: puzzle stays (based on solving time, not ownership)
                    // Just update the card with new badges (sell/swap badge removed)
                    $solvedItem = $this->getPlayerSolvedPuzzles->byPuzzleIdAndPlayerId($puzzleId, $loggedPlayer->playerId);
                    $puzzleStatuses = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer->playerId);
                    $templateParams['item'] = $solvedItem;
                    $templateParams['puzzle_statuses'] = $puzzleStatuses;
                } elseif ($context === 'list') {
                    // For list context, fetch remaining count to update the counter
                    $templateParams['remaining_count'] = $this->getSellSwapListItems->countByPlayerId($loggedPlayer->playerId);
                }

                return $this->render('sell-swap/_mark_sold_stream.html.twig', $templateParams);
            }

            // Non-Turbo request: redirect with flash message
            $this->addFlash('success', $message);

            return $this->redirectToRoute('sell_swap_list_detail', ['playerId' => $loggedPlayer->playerId]);
        }

        // Handle GET - show modal/form
        $favoritePlayers = $this->getFavoritePlayers->forPlayerId($loggedPlayer->playerId);
        $conversationPartners = $this->getConversationPartnersForListing->forListingAndSeller($itemId, $loggedPlayer->playerId);

        // Every puzzle that leaves with the sale, a hidden one too: the seller has it at home, and no number is said
        $puzzleIds = [$puzzleId];

        foreach ($this->boxPuzzleRepository->ofOffers([$sellSwapListItem])[$itemId] ?? [] as $place) {
            $puzzleIds[] = $place->puzzle->id->toString();
        }

        $templateParams = [
            'item_id' => $itemId,
            'box' => $boxName === null ? null : $this->getOfferedBoxes->ofOffers([$itemId])[$itemId] ?? null,
            'puzzle' => $sellSwapListItem->puzzle,
            'puzzle_id' => $puzzleId,
            'form' => $form,
            // What the sale will do at home (docs/features/collections/home-collection/README.md "Selling and swapping")
            'owned_copies' => array_values($this->getCollectionItems->ownedCopiesOf($loggedPlayer->playerId, $puzzleIds)),
            // "Also add it to my list" - the member's collections for sold puzzles (CollectionType), mostly none
            'sold_lists' => $loggedPlayer->activeMembership ? $this->soldLists($loggedPlayer->playerId) : [],
            // What was chosen before a code was refused
            'keeps' => $request->request->getString('remove_from_collection') === '0',
            'how_chosen' => $request->request->getString('how', 'sold'),
            'sold_list_chosen' => $request->request->getString('sold_list'),
            'asks_how' => $sellSwapListItem->listingType === ListingType::Both,
            'borrow_asks' => $this->getBorrowRequests->openAsksOfPuzzles($loggedPlayer->playerId, $puzzleIds),
            'favorite_players' => $favoritePlayers,
            'conversation_partners' => $conversationPartners,
            // From the address when the window opens, a refused form sends it itself
            'context' => $request->request->getString('context', $request->query->getString('context', 'detail')),
            'collection_id' => $request->request->getString('collection_id', $request->query->getString('collection_id', '')),
        ];

        // Turbo Frame request - return frame content only
        if ($request->headers->get('Turbo-Frame') === 'modal-frame') {
            return $this->render('sell-swap/mark_sold_modal.html.twig', $templateParams);
        }

        // Non-Turbo request: return full page for progressive enhancement
        return $this->render('sell-swap/mark_sold.html.twig', $templateParams);
    }

    private function chosenSoldList(Request $request, bool $activeMembership): null|string
    {
        $soldListId = $request->request->getString('sold_list');

        return $activeMembership && Uuid::isValid($soldListId) ? $soldListId : null;
    }

    /**
     * @return array<string, string> collection id => name
     */
    private function soldLists(string $playerId): array
    {
        $lists = [];

        foreach ($this->getPlayerCollections->byPlayerId($playerId, true) as $collection) {
            if ($collection->collectionId !== null && $collection->type?->takesSoldPuzzles() === true) {
                $lists[$collection->collectionId] = $collection->name;
            }
        }

        return $lists;
    }
}
